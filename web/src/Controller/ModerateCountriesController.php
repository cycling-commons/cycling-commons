<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Onboarding\CountryCoverage;
use App\Routing\LocalePrefix;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Countries desk: which countries have the base content, and where the gaps are.
 *
 * @see docs/specs/moderation-and-contribution.md §5.7
 *
 * @api
 */
#[Route(LocalePrefix::PATHS)]
#[IsGranted('ROLE_CURATOR')]
final class ModerateCountriesController extends AbstractController
{
    public function __construct(private readonly CountryCoverage $coverage)
    {
    }

    #[Route('/moderate/countries', name: 'moderate_countries', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $locale = $request->getLocale();
        $onlyGaps = $request->query->getBoolean('gaps');
        $rows = [];
        foreach ($this->coverage->rows() as $row) {
            if ($onlyGaps && 0 === $row['gaps']) {
                continue;
            }
            $row['name'] = Countries::exists($row['code']) ? Countries::getName($row['code'], $locale) : $row['code'];
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int => strcoll($a['name'], $b['name']));

        return $this->render('moderate_countries/index.html.twig', ['rows' => $rows, 'only_gaps' => $onlyGaps]);
    }
}
