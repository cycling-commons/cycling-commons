<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Contribution;

use App\Catalog\CatalogFormRegistry;
use App\Catalog\Entity\Submission;
use App\Contribution\SubmissionChangeSummary;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a rider is shown about their own contribution.
 *
 * The point of the class is that a rider never has to read a field KEY, so the
 * label resolution is what these tests actually guard.
 */
final class SubmissionChangeSummaryTest extends TestCase
{
    private function summary(): SubmissionChangeSummary
    {
        return new SubmissionChangeSummary(new CatalogFormRegistry(), new IdentityTranslator());
    }

    /** @param array<string, mixed> $changes */
    private function submission(string $letter, array $changes): Submission
    {
        $sub = new Submission();
        $sub->setLetter($letter);
        $sub->setChanges($changes);

        return $sub;
    }

    /** A curator sees where a person's count comes from before approving it (§3.1g). */
    public function testAPopulationShowsItsYearAndItsSource(): void
    {
        $sub = $this->submission('', ['fact:population' => [
            'was' => ['value' => 491792, 'year' => 2017],
            'now' => ['value' => 5957493, 'year' => 2024, 'source' => 'https://census.test/oregon'],
        ]]);
        $rows = $this->summary()->rows($sub);

        self::assertSame('491,792 (2017)', $rows[0]['was']);
        self::assertSame('5,957,493 (2024) · https://census.test/oregon', $rows[0]['now']);
    }

    /** A value as OpenStreetMap had it is no change, so the card leaves it out (owner 2026-10-26). */
    public function testAValueAsItWasIsNoRow(): void
    {
        $sub = $this->submission('A', [
            'roadType' => ['was' => 'Local road', 'now' => 'Local road'],
            'surface' => ['was' => null, 'now' => 'Asphalt'],
        ]);
        $rows = $this->summary()->rows($sub);

        self::assertCount(1, $rows);
        self::assertSame('Asphalt', $rows[0]['now']);
    }

    /** A road's OSM ways are filled by the server and named by the card's OSM chip: no row. */
    public function testARoadsOsmWaysAreNoRow(): void
    {
        $sub = $this->submission('A', [
            'surface' => ['was' => null, 'now' => 'Asphalt'],
            'waysSpanned' => ['was' => null, 'now' => ['way/6571337', 'way/6571344']],
        ]);
        $rows = $this->summary()->rows($sub);

        self::assertSame(['Asphalt'], array_column($rows, 'now'));
    }

    public function testATownOrRegionTextIsNamedWithItsLanguage(): void
    {
        $sub = $this->submission('', ['text:nl' => ['was' => 'Oud.', 'now' => 'Nieuw.']]);
        $rows = $this->summary()->rows($sub);

        self::assertSame('place_text.change_label', $rows[0]['label'], 'a label key, never the raw `text:nl`');
        self::assertSame('Oud.', $rows[0]['was']);
        self::assertSame('Nieuw.', $rows[0]['now']);
    }

    public function testALongTextShowsOnlyWhatChangedWithAFewWordsAround(): void
    {
        $was = 'Waar andere provincies eeuwenlang streden om bestaand land te behouden, werd Flevoland vanuit het niets geschapen op de zeebodem. Voormalige eilanden veranderden in heuvels midden in een zee van landbouwgrond.';
        $now = str_replace('landbouwgrond.', 'landbouwgrond..', $was);

        $rows = $this->summary()->rows($this->submission('', ['story:nl' => ['was' => $was, 'now' => $now]]));

        self::assertSame([
            ['type' => 'eq', 'text' => '… heuvels midden in een zee van'],
            ['type' => 'del', 'text' => 'landbouwgrond.'],
            ['type' => 'ins', 'text' => 'landbouwgrond..'],
        ], $rows[0]['diff'] ?? null);
    }

    public function testAShortValueHasNoWordDiff(): void
    {
        $rows = $this->summary()->rows($this->submission('', ['text:nl' => ['was' => 'Oud.', 'now' => 'Nieuw.']]));

        self::assertArrayNotHasKey('diff', $rows[0], 'two short values read best side by side');
    }

    public function testAFieldIsNamedTheWayTheFormAskedForIt(): void
    {
        $rows = $this->summary()->rows($this->submission('N', [
            'sq' => ['was' => 'Smooth', 'now' => 'Rough'],
        ]));

        self::assertSame([
            ['label' => 'Road quality', 'was' => 'Smooth', 'now' => 'Rough'],
        ], $rows, 'a rider reads "Road quality", never the sq key');
    }

    /** The label reads in the reader's language: the form's own words are catalog keys. */
    public function testAFieldLabelIsTranslated(): void
    {
        $nl = new class implements TranslatorInterface {
            /** @param array<string, mixed> $parameters */
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'Road quality' === $id ? 'Wegkwaliteit' : $id;
            }

            public function getLocale(): string
            {
                return 'nl';
            }
        };
        $rows = (new SubmissionChangeSummary(new CatalogFormRegistry(), $nl))->rows($this->submission('N', [
            'sq' => ['was' => 'Smooth', 'now' => 'Rough'],
        ]));

        self::assertSame('Wegkwaliteit', $rows[0]['label']);
    }

    /** A kind is shown by its name under its category, never by its code. */
    public function testAKindIsNamedUnderItsCategory(): void
    {
        $rows = $this->summary()->rows($this->submission('P', [
            'type' => ['was' => 'nature', 'now' => 'viewpoint'],
        ]));

        self::assertSame('item_type.scenic-views.label → Natural feature', $rows[0]['was']);
        self::assertSame('item_type.scenic-views.label → Viewpoint', $rows[0]['now']);
    }

    /** A desk row carries the stored blob, not the entity: the same rows come out. */
    public function testRowsFromAStoredBlobMatchTheEntity(): void
    {
        $changes = ['text:nl' => ['was' => 'Oud.', 'now' => 'Nieuw.'], 'sq' => ['was' => null, 'now' => 'Rough']];
        $sub = $this->submission('N', $changes);
        $sub->setPayload(['target' => 'region']);

        self::assertSame($this->summary()->rows($sub), $this->summary()->rowsFor('N', $changes, 'region'));
        self::assertSame('place_text.geography_change_label', $this->summary()->rowsFor('N', $changes, 'region')[0]['label'], 'a region text is its geography');
    }

    public function testAddingAMissingFieldHasNothingToStrikeOut(): void
    {
        $rows = $this->summary()->rows($this->submission('N', [
            'maxGradient' => ['was' => null, 'now' => '17'],
        ]));

        self::assertNull($rows[0]['was'], 'no previous value means no struck-out line');
        self::assertSame('17', $rows[0]['now']);
        // The label says WHICH measurement moved. "Max gradient" invited
        // comparison with a point maximum — Mur de Huy's famous ~26% is its
        // steepest hairpin, not its steepest sustained stretch. The width it is
        // measured over left the label on 2026-08-09 and now travels with the
        // value, per climb and in the reader's unit (account-and-auth.md §9).
        self::assertSame('Steepest sustained (%)', $rows[0]['label']);
    }

    /**
     * An empty string is "there was nothing here", not "the previous value was
     * the empty string" — rendering a struck-out blank teaches a rider nothing.
     */
    public function testAnEmptyPreviousValueCountsAsNoPreviousValue(): void
    {
        $rows = $this->summary()->rows($this->submission('B', [
            'note' => ['was' => '', 'now' => 'Frost-shut in winter'],
        ]));

        self::assertNull($rows[0]['was']);
    }

    public function testAMultiSelectReadsAsAListAndNotAsJson(): void
    {
        $rows = $this->summary()->rows($this->submission('O', [
            'accessibility' => ['was' => null, 'now' => ['Step-free', 'Handbike-friendly']],
        ]));

        self::assertSame('Step-free, Handbike-friendly', $rows[0]['now']);
    }

    /**
     * A field the registry no longer carries keeps its key rather than
     * vanishing. Showing `hairpinsOld` is honest; showing nothing would hide
     * part of what somebody actually submitted.
     */
    public function testAnUnknownFieldKeepsItsKey(): void
    {
        $rows = $this->summary()->rows($this->submission('N', [
            'hairpinsOld' => ['was' => null, 'now' => '3'],
        ]));

        self::assertSame('hairpinsOld', $rows[0]['label']);
    }

    /** Letter R (routes) has no registry field set; every row falls back. */
    public function testALetterWithNoRegistryEntryFallsBackToKeys(): void
    {
        $rows = $this->summary()->rows($this->submission('R', [
            'name' => ['was' => 'Old', 'now' => 'New'],
        ]));

        self::assertSame('name', $rows[0]['label']);
    }

    public function testAPayloadThatIsNotADiffIsSkippedRatherThanGuessedAt(): void
    {
        $rows = $this->summary()->rows($this->submission('N', [
            'sq' => 'Rough',                                  // not a {was, now} pair
            'tr' => ['was' => 'Quiet', 'now' => 'Busy'],
        ]));

        self::assertCount(1, $rows);
        self::assertSame('Traffic', $rows[0]['label']);
    }

    public function testNoChangesYieldsNoRows(): void
    {
        self::assertSame([], $this->summary()->rows($this->submission('N', [])));
    }
}
