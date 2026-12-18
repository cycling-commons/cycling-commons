<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Vote;

use App\Controller\MapController;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MapVoteLinkTest extends WebTestCase
{
    public function testTheMapKnowsWhereTheBallotIs(): void
    {
        $client = static::createClient();
        $client->request('GET', '/map');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('window.CC_VOTE_URL = "/vote";', (string) $client->getResponse()->getContent());
    }

    public function testTheMapNamesTheOpenRoundOnTheVoteButton(): void
    {
        $client = static::createClient();
        $client->request('GET', '/map');
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/window\.CC_VOTE_LABELS = \{"north":"Vote it into the best of [A-Z][a-z]+ [0-9-]+","south":"Vote it into the best of [A-Z][a-z]+ [0-9-]+"\};/', (string) $client->getResponse()->getContent());
    }

    public function testInDecemberTheNorthVotesForSpringAndTheSouthForAutumn(): void
    {
        self::bootKernel();
        $t = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $t);

        self::assertSame(
            ['north' => 'Vote it into the best of Spring 2027', 'south' => 'Vote it into the best of Autumn 2027'],
            MapController::voteLabels($t, new \DateTimeImmutable('2026-12-18 17:00 UTC')),
        );
        self::assertInstanceOf(LocaleAwareInterface::class, $t);
        $t->setLocale('nl');
        self::assertSame('Stem erop: het beste van de lente 2027', MapController::voteLabels($t, new \DateTimeImmutable('2026-12-18 17:00 UTC'))['north']);
    }
}
