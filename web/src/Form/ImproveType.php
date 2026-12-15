<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Form;

use App\Catalog\CatalogField;
use App\Catalog\CatalogFormRegistry;
use App\Catalog\Entity\Item;
use App\Catalog\FieldKind;
use App\Catalog\ItemType;
use App\Catalog\LocationMode;
use App\Catalog\ServiceKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Type-aware improve / add-location wizard. Details come from the catalog registry.
 *
 * @see docs/specs/moderation-and-contribution.md §1.4
 *
 * @api
 */
final class ImproveType extends AbstractType
{
    private const string CONDITION = 'condition';

    public function __construct(
        private readonly CatalogFormRegistry $registry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Label => value, the labels in alphabetical order of the rider's language
     * when the field asks for it (a kind list: owner 2026-10-08).
     *
     * @return array<string, string>
     */
    private function selectChoices(CatalogField $field): array
    {
        if ([] === $field->choiceLabels) {
            return array_combine($field->choices, $field->choices);
        }
        $labels = $field->choiceLabels;
        if ($field->sortChoices) {
            $collator = new \Collator($this->translator->getLocale());
            uasort($labels, fn (string $a, string $b): int => (int) $collator->compare($this->translator->trans($a), $this->translator->trans($b)));
        }

        return array_flip($labels);
    }

    /** @param array<array-key,mixed> $options */
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $type = $options['catalog_type'];
        \assert($type instanceof ItemType);
        $serviceKind = $options['service_kind'];
        \assert(null === $serviceKind || $serviceKind instanceof ServiceKind);
        $fieldSet = $this->registry->for($type, $serviceKind);
        /** @var array<string, scalar|list<string>|null> $current */
        $current = $options['current'];
        $addMode = (bool) $options['add_mode'];

        $details = $builder->create('details', FormType::class, ['label' => false, 'required' => false]);
        // Add: required name (docs/specs/moderation-and-contribution.md §1.1). Edit: optional; empty means leave unchanged.
        $details->add(Item::NAME_FIELD, TextType::class, [
            'label' => 'form.label_name',
            'required' => $addMode,
            'data' => $current[Item::NAME_FIELD] ?? null,
            'constraints' => $addMode
                ? [
                    new NotBlank(message: 'contribute.error.name_required'),
                    new Length(max: 120, maxMessage: 'contribute.error.field_too_long'),
                ]
                : [new Length(max: 120, maxMessage: 'contribute.error.field_too_long')],
        ]);
        foreach ($fieldSet->fields as $field) {
            if (Item::NAME_FIELD === $field->name) {
                continue;
            }
            if ($field->derived) {
                continue;
            }
            $this->addCatalogField($details, $field, $current, $addMode);
        }
        $builder->add($details);

        $extras = $builder->create('extras', FormType::class, ['label' => false, 'required' => false]);
        foreach ($fieldSet->addFields as $field) {
            if ($field->derived) {
                continue;
            }
            $this->addCatalogField($extras, $field, $current, $addMode);
        }
        $builder->add($extras);

        $builder
            ->add('subject', HiddenType::class, ['required' => false])
            // Upload uuids (docs/specs/photo-uploads.md §4); intake re-validates ownership.
            ->add('mediaIds', HiddenType::class, ['required' => false])
            // Descriptions keyed by upload uuid, the copy that survives a Next
            // pressed before the live save landed (photo-uploads.md §5e).
            ->add('mediaAlts', HiddenType::class, ['required' => false])
            ->add('lat', HiddenType::class, ['required' => false])
            ->add('lng', HiddenType::class, ['required' => false])
            ->add('place', HiddenType::class, ['required' => false])
            // The curator's answer to "is this already in OpenStreetMap?":
            // an OSM ref, or `none` for "it is not". Hidden because the
            // choice is a list of candidates near the point, which only
            // exists once the point does (assets/contribute/osm-answer.js).
            // A rider is never asked (catalog-data-model.md §5b), and a value
            // from one is ignored by the service.
            ->add('osmAnswer', HiddenType::class, ['required' => false])
            // The similar places near the pin that this one replaces, as the
            // rider left them ticked: `item:<id>` and OSM refs, comma-separated
            // (assets/contribute/similar.js). Read only when a curator
            // approves (ReplacedPlaces), and checked again there.
            ->add('replaces', HiddenType::class, ['required' => false])
            ->add('mode', HiddenType::class, ['required' => false])
            // A curator's optional "Mark it confirmed" on their own applied edit (moderation-and-contribution.md §1.6).
            ->add('confirmNow', CheckboxType::class, ['required' => false, 'label' => false])
        ;

        if (ItemType::Climbs === $type) {
            $builder
                ->add('route', HiddenType::class, ['label' => false, 'required' => false])
                ->add('grad', HiddenType::class, ['label' => false, 'required' => false])
                ->add('steep', HiddenType::class, ['label' => false, 'required' => false])
                ->add('avg', HiddenType::class, ['label' => false, 'required' => false])
                ->add('steepPoint', HiddenType::class, ['label' => false, 'required' => false])
            ;
        }

        if (LocationMode::Segment === $type->locationMode()) {
            $builder->add('segment', HiddenType::class, ['label' => false, 'required' => false]);
        }

        // A new scenic view more than 250 m from a bike way needs the rider to
        // overrule the warning (scenic-views.md). Present, even empty, marks the
        // submission as coming from this form, where the rider can be asked.
        if ($addMode && ItemType::ScenicViews === $type) {
            $builder->add('bikewayOverride', HiddenType::class, ['label' => false, 'required' => false]);
        }
    }

    /**
     * A field's registry default preselects only on a NEW place, where nothing
     * is stored yet and the rider sees what is picked before sending it. On a
     * place that exists, an empty stored value shows as the empty first
     * option: preselecting there would store an answer nobody gave the first
     * time somebody saved the form for another reason.
     *
     * @param array<string, scalar|list<string>|null> $current
     */
    private function addCatalogField(FormBuilderInterface $builder, CatalogField $field, array $current, bool $addMode): void
    {
        $attr = [];
        if ('' !== $field->placeholder) {
            $attr['placeholder'] = $field->placeholder;
        }

        $data = $current[$field->name] ?? ($addMode && '' !== $field->default ? $field->default : null);

        match ($field->kind) {
            FieldKind::Select => $builder->add($field->name, ChoiceType::class, [
                'label' => $field->label,
                'required' => false,
                // The empty first option is what an unanswered field shows.
                // "Still as mapped?" says so in words: it is the question only
                // a rider who looked can answer, and it has no default anywhere
                // (catalog-data-model.md §7).
                'placeholder' => self::CONDITION === $field->name ? 'improve.condition.not_checked' : '—',
                'choices' => $this->selectChoices($field),
                'data' => $data,
            ]),
            FieldKind::MultiSelect => $builder->add($field->name, ChoiceType::class, [
                'label' => $field->label,
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choices' => array_combine($field->choices, $field->choices),
                'data' => self::multiData($current[$field->name] ?? null, $field->choices),
            ]),
            FieldKind::Links => $builder->add($field->name, HiddenType::class, [
                'label' => $field->label,
                'required' => false,
                'data' => \is_array($current[$field->name] ?? null)
                    ? json_encode($current[$field->name], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)
                    : '',
                'attr' => ['data-links-editor' => $field->label],
            ]),
            FieldKind::Textarea => $builder->add($field->name, TextareaType::class, [
                'label' => $field->label,
                'required' => false,
                'data' => $data,
                'attr' => $attr,
                'constraints' => CatalogFieldConstraints::for($field),
            ]),
            FieldKind::Text => $builder->add($field->name, TextType::class, [
                'label' => $field->label,
                'required' => false,
                'data' => $data,
                'attr' => $attr,
                'constraints' => CatalogFieldConstraints::for($field),
            ]),
            FieldKind::Url => $builder->add($field->name, UrlType::class, [
                'label' => $field->label,
                'required' => false,
                'default_protocol' => null,
                'data' => $data,
                'attr' => $attr,
                'constraints' => CatalogFieldConstraints::for($field),
            ]),
        };
    }

    /**
     * A multi-choice field's ticks: a stored list, or a single value saved while
     * the field took one answer. Values the choices no longer hold are dropped.
     *
     * @param list<string> $choices
     *
     * @return list<string>
     */
    private static function multiData(mixed $stored, array $choices): array
    {
        $values = \is_array($stored) ? $stored : (\is_string($stored) && '' !== $stored ? [$stored] : []);

        return array_values(array_filter($values, static fn (mixed $v): bool => \is_string($v) && \in_array($v, $choices, true)));
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'catalog_type' => ItemType::default(),
            'current' => [],
            'service_kind' => null,
            'add_mode' => false,
        ]);
        $resolver->setAllowedTypes('catalog_type', ItemType::class);
        $resolver->setAllowedTypes('current', 'array');
        $resolver->setAllowedTypes('service_kind', ['null', ServiceKind::class]);
        $resolver->setAllowedTypes('add_mode', 'bool');
    }
}
