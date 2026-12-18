<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Account\DisplayNameCheck;
use App\Account\RowsPerPage;
use App\Account\UpdatesSubscription;
use App\Entity\User;
use App\Form\EmailSettingsType;
use App\Form\SettingsPasswordType;
use App\Form\SettingsType;
use App\Map\MapPresets;
use App\Map\PresetCatalog;
use App\Media\RiderCreditSync;
use App\Routing\LocalePrefix;
use App\Scout\Link\OAuthClients;
use App\Scout\Link\OAuthServer;
use App\Service\BaseLocationService;
use App\Service\UserDeletionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Account settings. Email is read-only here.
 *
 * @see docs/specs/account-and-auth.md §8
 *
 * @api
 */
#[Route(LocalePrefix::PATHS)]
#[IsGranted('ROLE_USER')]
final class SettingsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UserDeletionService $deletionService,
        private readonly BaseLocationService $baseLocations,
        private readonly Connection $db,
        private readonly RiderCreditSync $creditSync,
        private readonly UpdatesSubscription $updates,
        private readonly DisplayNameCheck $nameCheck,
        private readonly MapPresets $mapPresets,
        private readonly PresetCatalog $presetCatalog,
        // The one budget for every password check outside the login form
        // (rate_limiter.yaml password_reauth): no authenticator runs here, so
        // neither login throttling nor the account lockout would count these.
        private readonly RateLimiterFactoryInterface $passwordReauthLimiter,
    ) {
    }

    #[Route('/account/settings', name: 'settings')]
    public function index(Request $request, OAuthServer $oauth, OAuthClients $clients): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        // The form binds straight onto $user, so the old values have to be read
        // before handleRequest or they are already gone. Both of these are
        // stamped into every gallery entry this rider owns; see RiderCreditSync.
        $wasPublic = $user->isPublicProfile();
        $wasNamed = $user->getDisplayName();
        $wasSubscribed = $user->isUpdatesOptIn();
        $wasCadence = $user->getUpdatesCadence();

        $profileForm = $this->createForm(SettingsType::class, $user);
        $profileForm->handleRequest($request);

        if ($profileForm->isSubmitted() && $profileForm->isValid()) {
            $lat = $profileForm->get('baseLat')->getData();
            $lng = $profileForm->get('baseLng')->getData();
            $radius = $profileForm->get('baseRadiusKm')->getData();
            if ($profileForm->get('baseClear')->getData()) {
                $this->baseLocations->clear($user);
            } elseif (is_numeric($lat) && is_numeric($lng)) {
                $this->baseLocations->apply(
                    $user,
                    (float) $lat,
                    (float) $lng,
                    $profileForm->get('basePlace')->getData() ?: null,
                    is_numeric($radius) ? (int) $radius : $user->getBaseRadiusKm(),
                );
            } elseif ($user->hasBaseLocation() && is_numeric($radius) && (int) $radius !== $user->getBaseRadiusKm()) {
                $this->baseLocations->apply(
                    $user,
                    (float) $user->getBaseLat(),
                    (float) $user->getBaseLng(),
                    $user->getBasePlace(),
                    (int) $radius,
                );
            }
            // A photo credit is stored, not resolved, so turning the profile off
            // used to leave the name under every photo already on the map while
            // the photo page correctly showed none. Same for a rename.
            if ($user->isPublicProfile() !== $wasPublic || $user->getDisplayName() !== $wasNamed) {
                $this->creditSync->resync($user);
            }

            $this->em->flush();

            if (null !== $user->getLocale()) {
                $request->getSession()->set('_locale', $user->getLocale());
            } else {
                $request->getSession()->remove('_locale');
            }

            $this->addFlash('success', 'flash.profile_saved');

            return $this->redirectToRoute('settings');
        }

        $emailForm = $this->createForm(EmailSettingsType::class, $user);
        $emailForm->handleRequest($request);

        if ($emailForm->isSubmitted() && $emailForm->isValid()) {
            // Consent is proved by a record, not by a checkbox that used to be
            // ticked. @see App\Account\UpdatesSubscription
            $this->updates->applied($user, $wasSubscribed, $wasCadence);
            $this->em->flush();
            $this->addFlash('success', 'flash.emails_saved');

            return $this->redirectToRoute('settings', ['tab' => 'emails']);
        }

        $passwordForm = $this->createForm(SettingsPasswordType::class);
        $passwordForm->handleRequest($request);

        if ($passwordForm->isSubmitted() && $passwordForm->isValid()) {
            /** @var string $currentPassword */
            $currentPassword = $passwordForm->get('currentPassword')->getData();

            if (!$this->passwordTryAllowed($user)) {
                $this->addFlash('password_error', 'flash.reauth_too_many');

                return $this->redirectToRoute('settings', ['tab' => 'security']);
            }
            if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
                $this->addFlash('password_error', 'flash.current_password_incorrect');

                return $this->redirectToRoute('settings', ['tab' => 'security']);
            }

            /** @var string $newPassword */
            $newPassword = $passwordForm->get('newPassword')->getData();
            $user->setPassword($this->passwordHasher->hashPassword($user, $newPassword));
            $this->em->flush();

            $this->addFlash('success', 'flash.password_changed');

            return $this->redirectToRoute('settings', ['tab' => 'security']);
        }

        $activeTab = 'security' === $request->query->get('tab')
            || ($passwordForm->isSubmitted() && !$passwordForm->isValid())
            ? 'security'
            : match ($emailForm->isSubmitted() ? 'emails' : $request->query->get('tab')) {
                'emails' => 'emails',
                'presets' => 'presets',
                'data' => 'data',
                default => 'profile',
            };

        $baseRegionSlugs = [];
        if ([] !== $user->getBaseRegionIds()) {
            $rows = $this->db->fetchAllKeyValue(
                'SELECT id, slug FROM region WHERE id IN (:ids)',
                ['ids' => $user->getBaseRegionIds()],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($user->getBaseRegionIds() as $rid) {
                if (isset($rows[$rid])) {
                    $baseRegionSlugs[] = (string) $rows[$rid];
                }
            }
        }

        return $this->render('settings/index.html.twig', [
            'page_title' => 'meta.settings_title',
            'page_description' => 'meta.settings_description',
            'nav_active' => '',
            'cc_user' => $user,
            // Map presets (map-presets.md section 4): the list and the catalogue the editor draws.
            'map_presets' => $this->mapPresets->rowsFor($user),
            'preset_catalog' => $this->presetCatalog->build(),
            'profileForm' => $profileForm,
            'passwordForm' => $passwordForm,
            'emailForm' => $emailForm,
            'active_tab' => $activeTab,
            'base_region_slugs' => $baseRegionSlugs,
            // Scout app sign-ins (scout-app-link.md section 3.3): one row each, with Sign out.
            'app_sign_ins' => array_map(static fn (array $g): array => $g + ['name' => $clients->name($g['client_id'])], $oauth->grantsFor((int) $user->getId())),
            'has_approved_photos' => $user->isPublicProfile() && $this->hasApprovedPhotos($user),
            // The display-name hint, answered here too so it shows without
            // JavaScript, after a save as on any visit (account-and-auth.md §9).
            'name_in_use' => DisplayNameCheck::askable($user->getDisplayName())
                ? $this->nameCheck->inUse($user->getDisplayName(), $user->getId())
                : null,
        ]);
    }

    /**
     * Pager page-length; `back` is allowlisted (open-redirect).
     *
     * @see docs/specs/account-and-auth.md §9.4
     */
    #[Route('/account/settings/rows-per-page', name: 'settings_rows_per_page', methods: ['POST'])]
    public function rowsPerPage(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('rows_per_page', $request->request->get('_token'))) {
            $this->addFlash('error', 'flash.invalid_token');

            return $this->redirectToRoute('settings');
        }

        $choice = RowsPerPage::tryFrom((string) $request->request->get('rows'));
        if (null !== $choice) {
            $user->setRowsPerPage($choice);
            $em->flush();
        }

        $back = (string) $request->request->get('back', '');
        // docs/specs/account-and-auth.md §9.4 — same allowlist as LocaleController (open-redirect).
        $safe = 1 === preg_match('#\A/(?![/\\\\])[^\x00-\x1F\x7F\\\\]*\z#', $back);

        return $this->redirect($safe ? $back : $this->generateUrl('settings'));
    }

    /**
     * @see docs/specs/account-and-auth.md §10
     */
    #[Route('/account/settings/delete-request', name: 'settings_delete_request', methods: ['POST'])]
    public function deleteRequest(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('delete_request', $request->request->get('_token'))) {
            $this->addFlash('error', 'flash.invalid_token');

            return $this->redirectToRoute('settings', ['tab' => 'data']);
        }

        // Password re-check before issuing a deletion code (shared-session).
        $password = (string) $request->request->get('current_password', '');
        if ('' !== $password && !$this->passwordTryAllowed($user)) {
            $this->addFlash('error', 'flash.reauth_too_many');

            return $this->redirectToRoute('settings', ['tab' => 'data']);
        }
        if ('' === $password || !$this->passwordHasher->isPasswordValid($user, $password)) {
            $this->addFlash('error', 'flash.current_password_incorrect');

            return $this->redirectToRoute('settings', ['tab' => 'data']);
        }

        $this->deletionService->requestDeletion($user);
        $this->addFlash('success', 'flash.deletion_code_sent');

        return $this->redirectToRoute('settings', ['tab' => 'data']);
    }

    /**
     * Sign one Scout app out: its tokens stop working at once.
     *
     * @see docs/specs/scout-app-link.md §3.3
     */
    #[Route('/account/settings/apps/{id}/sign-out', name: 'settings_app_sign_out', requirements: ['id' => '\d{1,18}'], methods: ['POST'])]
    public function appSignOut(int $id, Request $request, OAuthServer $oauth): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if (!$this->isCsrfTokenValid('app_sign_out', $request->request->getString('_token'))) {
            $this->addFlash('error', 'flash.invalid_token');
        } elseif ($oauth->revokeGrant((int) $user->getId(), $id)) {
            $this->addFlash('success', 'flash.app_signed_out');
        }

        return $this->redirectToRoute('settings', ['tab' => 'security', '_fragment' => 'apps']);
    }

    /**
     * @see docs/specs/account-and-auth.md §10
     */
    #[Route('/account/settings/delete-confirm', name: 'settings_delete_confirm', methods: ['POST'])]
    public function deleteConfirm(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('delete_confirm', $request->request->get('_token'))) {
            $this->addFlash('error', 'flash.invalid_token');

            return $this->redirectToRoute('settings', ['tab' => 'data']);
        }

        $code = (string) $request->request->get('deletion_code', '');

        // docs/specs/photo-uploads.md §6: the credit choice is stored with a
        // right code only, before the purge reads it.
        if (!$this->deletionService->confirmDeletion($user, $code, $request->request->getBoolean('keep_media_credit'))) {
            $this->addFlash('error', 'flash.deletion_code_invalid');

            return $this->redirectToRoute('settings', ['tab' => 'data']);
        }

        $request->getSession()->invalidate();

        $this->addFlash('success', 'flash.account_deleted');

        return $this->redirectToRoute('home');
    }

    /** @see docs/specs/photo-uploads.md §6 */
    /** Spend one try from the rider's password budget; false once it is gone. */
    private function passwordTryAllowed(User $user): bool
    {
        return $this->passwordReauthLimiter->create('user-'.(string) $user->getId())->consume()->isAccepted();
    }

    private function hasApprovedPhotos(User $user): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM media_upload WHERE user_id = ? AND status = 'approved' LIMIT 1",
            [(int) $user->getId()],
        );
    }
}
