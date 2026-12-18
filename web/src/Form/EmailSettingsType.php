<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Form;

use App\Account\UpdatesCadence;
use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The Emails tab of the settings: every mail a rider can switch on or off.
 *
 * @see docs/specs/account-and-auth.md §9
 *
 * @api
 */
final class EmailSettingsType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // Release notes only, off unless a rider asks for it, and the
            // consent behind it is recorded rather than assumed.
            // @see \App\Account\UpdatesConsent
            ->add('updatesOptIn', CheckboxType::class, [
                'label' => 'form.label_updates_opt_in',
                'required' => false,
                'help' => 'form.help_updates_opt_in',
            ])
            // How often, as one choice on the same list so nobody gets the
            // same news twice. Saved whatever the switch says; only the
            // switch decides whether anything is sent.
            ->add('updatesCadence', EnumType::class, [
                'class' => UpdatesCadence::class,
                'label' => 'settings.updates_cadence_legend',
                'required' => true,
                'expanded' => true,
                'choice_label' => static fn (UpdatesCadence $c): string => $c->labelKey(),
            ])
            // On for every account: one email before voting closes, only to a rider who voted (route-domain.md §8d).
            ->add('voteReminders', CheckboxType::class, [
                'label' => 'settings.vote_reminders',
                'required' => false,
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
        ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'emails';
    }
}
