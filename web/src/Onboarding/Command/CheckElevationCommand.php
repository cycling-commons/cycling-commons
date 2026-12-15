<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Onboarding\Command;

use App\Onboarding\Countries;
use App\Onboarding\CountryStatus;
use App\Onboarding\ElevationProbe;
use App\Onboarding\ElevationSample;
use App\Onboarding\ElevationUnreachable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Asks the elevation instance for 25 points of a country and fails when it has no tiles there.
 *
 * Valhalla answers null for a missing tile and 0 when no elevation is loaded,
 * both silently; a climb would then publish flat or without a profile.
 *
 * @api
 */
#[AsCommand(name: 'app:country:check-elevation', description: 'Fail when the elevation instance has no tiles for a country, or for any with --all')]
final class CheckElevationCommand extends Command
{
    private const float MAX_BAD_SHARE = 0.8;

    public function __construct(
        private readonly Countries $countries,
        private readonly ElevationSample $sample,
        private readonly ElevationProbe $probe,
    ) {
        parent::__construct();
    }

    /** @param list<float|null> $heights */
    public static function failed(array $heights): bool
    {
        return [] === $heights || self::badCount($heights) > self::MAX_BAD_SHARE * \count($heights);
    }

    /** @param list<float|null> $heights */
    private static function badCount(array $heights): int
    {
        return \count(array_filter($heights, static fn (?float $h): bool => null === $h || 0.0 === $h));
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('country', InputArgument::OPTIONAL, 'ISO 3166-1 alpha-2, e.g. DK');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Check every seeded or live country, one line each');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (true === $input->getOption('all')) {
            $failed = 0;
            foreach ($this->countries->checkable() as $cc) {
                $line = new BufferedOutput();
                $code = $this->check(new SymfonyStyle($input, $line), $cc, false);
                $failed += Command::SUCCESS === $code ? 0 : 1;
                $io->writeln(sprintf('%s  %s', $cc, self::lastMessage($line->fetch())));
            }

            return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
        }
        try {
            $cc = Countries::code((string) $input->getArgument('country'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage().' Or pass --all.');

            return Command::INVALID;
        }

        return $this->check($io, $cc, true);
    }

    /**
     * Checks one country and records the answer: heights found, or none. A
     * check that could not reach an instance records nothing, because it
     * learned nothing about the tiles.
     */
    private function check(SymfonyStyle $io, string $cc, bool $table): int
    {
        if (!\in_array($this->countries->status($cc), [CountryStatus::Seeded, CountryStatus::Live], true)) {
            $io->error(sprintf('%s has no region rows yet; check-elevation needs a seeded or live country.', $cc));

            return Command::FAILURE;
        }
        // A live country with added regions checks only those: the rest already passed.
        $pending = $this->countries->pendingRegions($cc);
        $points = $this->sample->points($cc, [] !== $pending);
        if ([] === $points) {
            $io->error(sprintf('%s has no region geometry to sample.', $cc));

            return Command::FAILURE;
        }

        $rows = [];
        $heights = [];
        foreach ($points as $p) {
            $endpoint = $this->probe->endpointFor($p['lat'], $p['lon']);
            if ('' === $endpoint) {
                $io->error(sprintf('There is no elevation endpoint for %.4f, %.4f: ELEVATION_URL is unset.', $p['lat'], $p['lon']));

                return Command::FAILURE;
            }
            try {
                $h = $this->probe->height($endpoint, $p['lat'], $p['lon']);
            } catch (ElevationUnreachable $e) {
                $io->error(sprintf('%s. Fix the instance, then rerun app:country:check-elevation %s.', $e->getMessage(), $cc));

                return Command::FAILURE;
            }
            $heights[] = $h;
            $rows[] = [sprintf('%.4f', $p['lat']), sprintf('%.4f', $p['lon']), $endpoint, null === $h ? 'null' : sprintf('%.1f', $h)];
        }
        if ($table) {
            $io->table(['lat', 'lon', 'endpoint', 'height'], $rows);
        }

        $bad = self::badCount($heights);
        if (self::failed($heights)) {
            $this->countries->markElevationChecked($cc, false);
            $io->error(sprintf('%d of %d answers are null or 0: install DEM tiles for %s (wiki: Building elevation tiles), restart the instance, check ELEVATION_URLS, then run app:country:check-elevation %s and app:country:mark-live %s.', $bad, \count($heights), $cc, $cc, $cc));

            return Command::FAILURE;
        }
        $this->countries->markElevationChecked($cc, true);
        $io->success(sprintf('%s: %d of %d answers carry a height.', $cc, \count($heights) - $bad, \count($heights)));

        return Command::SUCCESS;
    }

    /** The closing [OK] or [ERROR] block of one country's output, on one line. */
    private static function lastMessage(string $out): string
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $out)), static fn (string $l): bool => '' !== $l));
        $start = 0;
        foreach ($lines as $i => $l) {
            if (str_starts_with($l, '[OK]') || str_starts_with($l, '[ERROR]')) {
                $start = $i;
            }
        }

        return (string) preg_replace('/\s+/', ' ', implode(' ', \array_slice($lines, $start)));
    }
}
