# SPDX-License-Identifier: AGPL-3.0-only
"""coverage.dispatch — staleness ordering, budget and cap, publish-once, exit
codes. The freshness view and the estimates are real (db fixture); run.main is
a recorded seam returning the exit code each test scripts."""
import contextlib
import os

import psycopg
import pytest

from coverage import dispatch, run
from coverage.load import ensure_schema
from coverage.tracker import RunTracker

_real_connect = psycopg.connect


@pytest.fixture()
def night(db, monkeypatch):
    """Wire the dispatcher to the test schema and script run.main's exit codes.

    Returns (calls, rcs): calls collects every argv the dispatcher hands to
    run.main; rcs maps region -> rc for --load-only calls ("tiles" for the
    publish), default 0."""
    ensure_schema(db)
    calls: list[list[str]] = []
    rcs: dict[str, int] = {}

    def fake_run_main(argv):
        calls.append(argv)
        if "--tiles-only" in argv:
            return rcs.get("tiles", 0)
        return rcs.get(argv[argv.index("--regions") + 1], 0)

    monkeypatch.setattr(dispatch, "run_main", fake_run_main)
    monkeypatch.setattr(dispatch.psycopg, "connect", lambda dsn: contextlib.nullcontext(db))
    monkeypatch.setenv("COVERAGE_BUDGET_MIN", "240")
    monkeypatch.setenv("COVERAGE_MAX_REGIONS", "6")
    return calls, rcs


def _loads(calls):
    return [c[c.index("--regions") + 1] for c in calls if "--load-only" in c]


def _tiles(calls):
    return [c for c in calls if "--tiles-only" in c]


def _seed_load(db, slug, when, status="ok", run_id=None, steps=()):
    """A past run in which `slug` had a load step at `when` (plus extra ok steps)."""
    db.execute("INSERT INTO coverage_source (slug) VALUES (%s) ON CONFLICT DO NOTHING", (slug,))
    if run_id is None:
        run_id = RunTracker(db).start("dispatcher", 1)
    db.execute(
        "INSERT INTO coverage_run_step (run_id, region, step, started_at, seconds, status) "
        "VALUES (%s, %s, 'load', %s, 10, %s)", (run_id, slug, when, status))
    for name, seconds in steps:
        db.execute(
            "INSERT INTO coverage_run_step (run_id, region, step, started_at, seconds, status) "
            "VALUES (%s, %s, %s, %s, %s, 'ok')", (run_id, slug, name, when, seconds))
    db.commit()
    return run_id


def _run_status(db):
    return db.execute(
        "SELECT status, regions_loaded, published_url FROM coverage_run "
        "WHERE trigger = 'dispatcher' ORDER BY id DESC LIMIT 1").fetchone()


def test_never_loaded_regions_come_first_then_oldest(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b,c")
    _seed_load(db, "b", "2026-09-20 01:00+00")
    _seed_load(db, "c", "2026-09-18 01:00+00")
    assert dispatch.main() == 0
    assert _loads(calls) == ["a", "c", "b"]


def test_a_region_that_failed_last_night_sorts_before_one_that_succeeded(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "x,y,z")
    _seed_load(db, "x", "2026-09-17 01:00+00")
    _seed_load(db, "x", "2026-09-20 01:00+00", status="failed")   # last night failed
    _seed_load(db, "y", "2026-09-20 01:00+00")                    # last night ok
    _seed_load(db, "z", "2026-09-20 01:00+00", status="failed")   # only ever failed
    assert dispatch.main() == 0
    assert _loads(calls) == ["z", "x", "y"]


def test_max_regions_caps_attempts(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b,c,d")
    monkeypatch.setenv("COVERAGE_MAX_REGIONS", "2")
    assert dispatch.main() == 0
    assert _loads(calls) == ["a", "b"]
    assert len(_tiles(calls)) == 1


def test_budget_stops_before_a_region_whose_estimate_does_not_fit(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "fresh,big,small")
    monkeypatch.setenv("COVERAGE_BUDGET_MIN", "1")
    # big: 10 (load) + 50 + 30 = 90 s of ok steps -> 1.5 x = 135 s, over a 60 s budget.
    # A failed step in the same run is not counted; an older run is not the one used.
    run_id = _seed_load(db, "big", "2026-09-18 01:00+00", steps=[("download", 50), ("filter", 30)])
    db.execute(
        "INSERT INTO coverage_run_step (run_id, region, step, started_at, seconds, status) "
        "VALUES (%s, 'big', 'near_way', '2026-09-18 01:00+00', 999, 'failed')", (run_id,))
    _seed_load(db, "big", "2026-09-10 01:00+00", steps=[("download", 1)])
    _seed_load(db, "small", "2026-09-19 01:00+00", steps=[("download", 1)])
    db.commit()
    assert dispatch.estimate_seconds(db, "big") == pytest.approx(135.0)
    assert dispatch.estimate_seconds(db, "fresh") == 0.0
    db.commit()   # the SELECTs opened a txn; main() needs an idle connection to set autocommit
    assert dispatch.main() == 0
    # fresh (never loaded) always runs first; big does not fit, and the loop
    # stops there rather than skipping ahead to small.
    assert _loads(calls) == ["fresh"]
    assert len(_tiles(calls)) == 1


def test_tiles_only_runs_once_after_the_loads_with_the_whole_universe(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    assert dispatch.main() == 0
    tiles = _tiles(calls)
    assert len(tiles) == 1
    assert tiles[0][tiles[0].index("--regions") + 1] == "a,b"
    run_id = str(db.execute("SELECT max(id) FROM coverage_run").fetchone()[0])
    assert all(c[c.index("--run-id") + 1] == run_id for c in calls if "--run-id" in c)
    assert all("dispatcher" in c for c in calls if "--load-only" in c)
    assert _run_status(db) == ("ok", 2, None)


def test_nothing_loaded_means_no_publish_and_a_failed_run(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    rcs.update(a=1, b=1)
    assert dispatch.main() == 1
    assert _loads(calls) == ["a", "b"]
    assert _tiles(calls) == []
    assert _run_status(db) == ("failed", 0, None)


def test_lock_held_aborts_the_night_with_rc_2(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b,c")
    rcs.update(b=2)
    assert dispatch.main() == 2
    assert _loads(calls) == ["a", "b"]
    assert _tiles(calls) == []
    assert _run_status(db)[0] == "failed"


def test_a_failed_region_exits_1_but_the_publish_still_happens(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    rcs.update(a=1)

    real = dispatch.run_main

    def publishing_run_main(argv):
        rc = real(argv)
        if "--tiles-only" in argv:
            # What run.main's upload step leaves behind for the dispatcher to read back.
            t = RunTracker(db)
            t.attach(int(argv[argv.index("--run-id") + 1]))
            t.record(None, "upload", 3.0, detail="http://bucket/coverage/20260921.pmtiles")
        return rc

    monkeypatch.setattr(dispatch, "run_main", publishing_run_main)
    assert dispatch.main() == 1
    assert _loads(calls) == ["a", "b"]
    assert len(_tiles(calls)) == 1
    assert _run_status(db) == ("partial", 1, "http://bucket/coverage/20260921.pmtiles")


def test_a_failed_publish_exits_1(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a")
    rcs["tiles"] = 1
    assert dispatch.main() == 1
    assert _run_status(db) == ("partial", 1, None)


def test_each_loaded_region_gets_its_line_extracts_then_one_publish_pass_per_family(
        db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "europe/belgium,europe/netherlands")
    assert dispatch.main() == 0
    flags = [tuple(a for a in c if a.startswith("--")) for c in calls]
    assert flags[:4] == [("--load-only", "--regions", "--run-id", "--trigger"),
                         ("--routes", "--extract-only", "--regions", "--run-id"),
                         ("--surface", "--extract-only", "--regions", "--run-id"),
                         ("--roadpieces", "--extract-only", "--regions", "--run-id")]
    # One night, one row: the extracts join the dispatcher's run, not their own.
    assert calls[1][calls[1].index("--run-id") + 1] == calls[0][calls[0].index("--run-id") + 1]
    assert flags[-4:] == [("--tiles-only", "--regions", "--run-id"),
                          ("--routes", "--regions", "--run-id"),
                          ("--surface", "--regions", "--run-id"),
                          ("--roadpieces", "--regions", "--run-id")]
    night = calls[-1][calls[-1].index("--run-id") + 1]
    assert calls[-2][calls[-2].index("--run-id") + 1] == night


def test_a_failed_line_extract_is_recorded_but_does_not_stop_the_night(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    real = dispatch.run_main

    def flaky_run_main(argv):
        if "--routes" in argv and "--extract-only" in argv and argv[argv.index("--regions") + 1] == "a":
            calls.append(argv)
            return 1
        return real(argv)

    monkeypatch.setattr(dispatch, "run_main", flaky_run_main)
    assert dispatch.main() == 1
    assert _loads(calls) == ["a", "b"]
    assert len(_tiles(calls)) == 1
    assert _run_status(db)[0] == "partial"
    steps = dict(db.execute(
        "SELECT step, status FROM coverage_run_step WHERE region = 'a' "
        "AND step IN ('routes_extract', 'surface_extract')").fetchall())
    assert steps == {"routes_extract": "failed", "surface_extract": "ok"}
    detail = db.execute(
        "SELECT detail FROM coverage_run_step WHERE region = 'a' "
        "AND step = 'routes_extract'").fetchone()[0]
    assert detail == "rc 1"


def test_nothing_loaded_means_no_line_extracts_and_no_publish_pass(db, night, monkeypatch):
    calls, rcs = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    rcs.update(a=1, b=1)
    assert dispatch.main() == 1
    assert not any("--extract-only" in c for c in calls)
    assert not any(("--routes" in c or "--surface" in c) and "--tiles-only" not in c
                   and "--extract-only" not in c for c in calls)


def test_offline_restores_previous_env_value_including_on_exception(monkeypatch):
    monkeypatch.setenv("COVERAGE_PBF_OFFLINE", "0")
    with pytest.raises(ValueError):
        with dispatch._offline():
            assert os.environ["COVERAGE_PBF_OFFLINE"] == "1"
            raise ValueError("boom")
    assert os.environ["COVERAGE_PBF_OFFLINE"] == "0"

    monkeypatch.delenv("COVERAGE_PBF_OFFLINE", raising=False)
    with dispatch._offline():
        assert os.environ["COVERAGE_PBF_OFFLINE"] == "1"
    assert "COVERAGE_PBF_OFFLINE" not in os.environ


def test_a_raising_line_pass_is_a_failed_publish_and_the_night_goes_on(db, night, monkeypatch, capsys):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a")
    real = dispatch.run_main

    def raising_routes(argv):
        if argv[0] == "--routes" and "--extract-only" not in argv:
            calls.append(argv)
            raise RuntimeError("tippecanoe died")
        return real(argv)

    monkeypatch.setattr(dispatch, "run_main", raising_routes)
    assert dispatch.main() == 1
    flags = [c[0] for c in calls if "--extract-only" not in c and "--load-only" not in c]
    assert flags == ["--tiles-only", "--routes", "--surface", "--roadpieces"]
    assert _run_status(db)[:2] == ("partial", 1)
    err = capsys.readouterr().err
    assert "[dispatch] --routes FAILED: tippecanoe died" in err


def test_a_line_pass_that_finds_its_lock_held_is_a_failed_publish(db, night, monkeypatch, capsys):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a")
    real = dispatch.run_main

    def locked_surface(argv):
        if argv[0] == "--surface" and "--extract-only" not in argv:
            calls.append(argv)
            return 2
        return real(argv)

    monkeypatch.setattr(dispatch, "run_main", locked_surface)
    assert dispatch.main() == 1
    assert _run_status(db)[:2] == ("partial", 1)
    assert "[dispatch] --surface: another --surface run holds its run lock" in capsys.readouterr().err


def test_a_line_extract_that_records_its_own_step_is_not_recorded_twice(db, night, monkeypatch):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a")
    real = dispatch.run_main

    def recording_run_main(argv):
        # What the real line run does with --run-id: one step on the dispatcher's row.
        if "--extract-only" in argv:
            calls.append(argv)
            t = RunTracker(db)
            t.attach(int(argv[argv.index("--run-id") + 1]))
            t.record("a", argv[0].lstrip("-") + "_extract", 5.0, detail="from the line run")
            return 0
        return real(argv)

    monkeypatch.setattr(dispatch, "run_main", recording_run_main)
    assert dispatch.main() == 0
    rows = db.execute(
        "SELECT step, count(*), min(detail) FROM coverage_run_step WHERE region = 'a' "
        "AND step IN ('routes_extract', 'surface_extract') GROUP BY step ORDER BY step").fetchall()
    assert rows == [("routes_extract", 1, "from the line run"), ("surface_extract", 1, "from the line run")]


@pytest.fixture()
def restart_database(db, monkeypatch):
    """Real sessions for the code under test, and a call that ends them all, as a Postgres restart does."""
    pids: list[int] = []

    def recording_connect(dsn, **kwargs):
        conn = _real_connect(dsn, options="-c search_path=coverage_pytest,public", **kwargs)
        pids.append(conn.info.backend_pid)
        return conn

    def restart():
        for pid in pids:
            db.execute("SELECT pg_terminate_backend(%s, 5000)", (pid,))
        db.commit()

    db.commit()   # an open transaction here would block the real sessions
    monkeypatch.setattr(psycopg, "connect", recording_connect)
    return restart


@pytest.mark.parametrize("during", ["--load-only", "--extract-only", "--roadpieces"])
def test_a_database_restart_during_a_long_pass_does_not_lose_the_run(
        night, db, restart_database, monkeypatch, during):
    calls, _ = night
    monkeypatch.setenv("COVERAGE_REGIONS", "a,b")
    real = dispatch.run_main

    def restarting_run_main(argv):
        if during in argv:
            restart_database()
        return real(argv)

    monkeypatch.setattr(dispatch, "run_main", restarting_run_main)
    assert dispatch.main() == 0
    assert _loads(calls) == ["a", "b"]
    assert _run_status(db) == ("ok", 2, None)


def test_the_dispatcher_waits_for_a_database_that_is_still_starting(db, night, monkeypatch):
    monkeypatch.setenv("COVERAGE_REGIONS", "a")
    refusals = iter([True, True])
    waits: list[float] = []

    def starting_connect(dsn):
        if next(refusals, False):
            raise psycopg.OperationalError("the database system is starting up")
        return contextlib.nullcontext(db)

    monkeypatch.setattr(dispatch.psycopg, "connect", starting_connect)
    monkeypatch.setattr(dispatch.time, "sleep", waits.append)
    assert dispatch.main() == 0
    assert len(waits) == 2
    assert _run_status(db) == ("ok", 1, None)


def test_the_dispatcher_gives_up_on_a_database_that_stays_down(night, monkeypatch):
    waits: list[float] = []

    def refusing_connect(dsn):
        raise psycopg.OperationalError("connection refused")

    monkeypatch.setattr(dispatch.psycopg, "connect", refusing_connect)
    monkeypatch.setattr(dispatch.time, "sleep", waits.append)
    with pytest.raises(psycopg.OperationalError, match="connection refused"):
        dispatch.main()
    assert 30 <= sum(waits) <= 300


def test_a_line_run_that_loses_its_lock_session_still_succeeds(restart_database, monkeypatch, capsys):
    """The tiles are live by then: only the unlock meets the dead session."""
    def published(*args, **kwargs):
        restart_database()
        return 0

    monkeypatch.setattr(run, "_roadpieces_pass", published)
    assert run._run_roadpieces(["a"], None, None) == 0
    assert "[roadpieces] the run lock's session was lost" in capsys.readouterr().err


def test_a_lost_lock_session_does_not_hide_the_error_of_the_line_run(restart_database, monkeypatch):
    def failing(*args, **kwargs):
        restart_database()
        raise RuntimeError("tippecanoe died")

    monkeypatch.setattr(run, "_roadpieces_pass", failing)
    with pytest.raises(RuntimeError, match="tippecanoe died"):
        run._run_roadpieces(["a"], None, None)
