<?php

namespace framecreative\persitefieldoptions;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\Plugin;
use craft\base\SavableComponent;
use craft\events\DefineBehaviorsEvent;
use craft\events\DefineInputOptionsEvent;
use craft\events\FieldEvent;
use craft\events\ModelEvent;
use craft\events\TemplateEvent;
use craft\fields\BaseOptionsField;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\data\SingleOptionFieldData;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\services\Fields;
use craft\web\View;
use framecreative\persitefieldoptions\behaviors\SiteOptionsBehavior;
use framecreative\persitefieldoptions\web\assets\settings\SettingsAsset;
use yii\base\Event;

/**
 * Lets each site use a subset of an options field's main list.
 *
 * Applies to every field extending BaseOptionsField (Dropdown, Radio Buttons, Checkboxes,
 * Multi-select, Button Group) without changing its field type.
 */
class PerSiteFieldOptions extends Plugin
{
    /**
     * Project config key holding `[fieldUid => [siteUid => [value, ...]]]`.
     */
    public const CONFIG_KEY = 'perSiteFieldOptions';

    public string $schemaVersion = '1.0.0';

    /**
     * Posted site lists waiting for their field save to succeed, keyed by field UID.
     *
     * @var array<string, array>
     */
    private array $_pending = [];

    public function init(): void
    {
        parent::init();

        $this->registerFieldSetting();
        $this->registerInputFilter();
        $this->registerValidation();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->registerSettingsUi();
        }
    }

    /**
     * Values allowed on a site, or null when the site uses the full list.
     */
    public static function allowedValues(BaseOptionsField $field, ?int $siteId): ?array
    {
        if (!$siteId) {
            return null;
        }

        $site = Craft::$app->getSites()->getSiteById($siteId, true);
        if (!$site) {
            return null;
        }

        return self::siteOptions($field)[$site->uid] ?? null;
    }

    public static function siteOptions(BaseOptionsField $field): array
    {
        $behavior = $field->getBehavior('siteOptions');
        return $behavior instanceof SiteOptionsBehavior ? $behavior->getSiteOptions() : [];
    }

    protected function afterUninstall(): void
    {
        Craft::$app->getProjectConfig()->remove(self::CONFIG_KEY, 'Remove site options');
    }

    private function registerFieldSetting(): void
    {
        // Lets the posted `siteOptions` setting be set on the field. It isn't added to the
        // field's own settings, so the field's config stays standard Craft.
        Event::on(BaseOptionsField::class, Model::EVENT_DEFINE_BEHAVIORS, function(DefineBehaviorsEvent $event) {
            $event->behaviors['siteOptions'] = SiteOptionsBehavior::class;
        });

        // Hold posted lists until the field save succeeds. The UID is set here for new fields
        // so the list can be matched up after saving; Craft keeps an existing UID.
        Event::on(BaseOptionsField::class, SavableComponent::EVENT_BEFORE_SAVE, function(ModelEvent $event) {
            /** @var BaseOptionsField $field */
            $field = $event->sender;
            $behavior = $field->getBehavior('siteOptions');
            if (!$behavior instanceof SiteOptionsBehavior || !$behavior->getIsExplicit()) {
                return;
            }

            $behavior->pruneSiteOptions();
            $field->uid ??= StringHelper::UUID();
            $this->_pending[$field->uid] = $behavior->getSiteOptions();
        });

        Event::on(Fields::class, Fields::EVENT_AFTER_SAVE_FIELD, function(FieldEvent $event) {
            $uid = $event->field->uid;
            $projectConfig = Craft::$app->getProjectConfig();
            $path = self::CONFIG_KEY . ".$uid";

            if (array_key_exists($uid, $this->_pending)) {
                $siteOptions = $this->_pending[$uid];
                unset($this->_pending[$uid]);

                if (!empty($siteOptions)) {
                    $projectConfig->set($path, $siteOptions, "Save site options for “{$event->field->handle}”");
                } elseif ($projectConfig->get($path) !== null) {
                    $projectConfig->remove($path, "Remove site options for “{$event->field->handle}”");
                }
                return;
            }

            // Field changed to a type without options
            if (
                !$event->field instanceof BaseOptionsField &&
                !$projectConfig->getIsApplyingExternalChanges() &&
                $projectConfig->get($path) !== null
            ) {
                $projectConfig->remove($path, "Remove site options for “{$event->field->handle}”");
            }
        });

        Event::on(Fields::class, Fields::EVENT_AFTER_DELETE_FIELD, function(FieldEvent $event) {
            $projectConfig = Craft::$app->getProjectConfig();
            $path = self::CONFIG_KEY . '.' . $event->field->uid;

            // On other environments the incoming config already has it removed
            if (!$projectConfig->getIsApplyingExternalChanges() && $projectConfig->get($path) !== null) {
                $projectConfig->remove($path, "Remove site options for “{$event->field->handle}”");
            }
        });
    }

    private function registerInputFilter(): void
    {
        Event::on(BaseOptionsField::class, BaseOptionsField::EVENT_DEFINE_OPTIONS, function(DefineInputOptionsEvent $event) {
            /** @var BaseOptionsField $field */
            $field = $event->sender;
            $element = $event->element;
            $allowed = $element ? self::allowedValues($field, $element->siteId) : null;

            if ($allowed === null) {
                return;
            }

            $keep = array_fill_keys($allowed, true);

            // Keep values already saved on the element so they aren't silently replaced.
            // Validation reports them instead.
            if (!$element->getIsFresh()) {
                foreach (self::selectedValues($event->value) as $value) {
                    $keep[$value] = true;
                }
            }

            $filtered = [];
            $pendingOptgroup = null;
            foreach ($event->options as $option) {
                if (isset($option['optgroup'])) {
                    $pendingOptgroup = $option;
                    continue;
                }
                if (!isset($keep[(string)($option['value'] ?? '')])) {
                    continue;
                }
                // Only output an optgroup once it has an option in it
                if ($pendingOptgroup !== null) {
                    $filtered[] = $pendingOptgroup;
                    $pendingOptgroup = null;
                }
                $filtered[] = $option;
            }

            $event->options = $filtered;
        });
    }

    private function registerValidation(): void
    {
        Event::on(Element::class, Element::EVENT_AFTER_VALIDATE, function(Event $event) {
            /** @var ElementInterface $element */
            $element = $event->sender;

            // Same scope as Craft's required-field check, so drafts and propagated sites can still save
            if ($element->getScenario() !== Element::SCENARIO_LIVE) {
                return;
            }

            $fieldLayout = $element->getFieldLayout();
            if (!$fieldLayout) {
                return;
            }

            foreach ($fieldLayout->getEditableCustomFieldElements($element) as $layoutElement) {
                $field = $layoutElement->getField();
                if (!$field instanceof BaseOptionsField || $element->hasErrors($field->handle)) {
                    continue;
                }

                $allowed = self::allowedValues($field, $element->siteId);
                if ($allowed === null) {
                    continue;
                }

                // Only values from the main list are checked, so custom options are left alone
                $selected = self::selectedValues($element->getFieldValue($field->handle));
                $invalid = array_diff(array_intersect($selected, self::optionValues($field)), $allowed, ['']);

                if (!empty($invalid)) {
                    $element->addError($field->handle, Craft::t('per-site-field-options','{attribute} has options that aren’t available on this site.', [
                        'attribute' => Craft::t('site', $field->name),
                    ]));
                }
            }
        });
    }

    private function registerSettingsUi(): void
    {
        // Covers the field edit page and the field slideout from the field layout designer
        Event::on(View::class, View::EVENT_AFTER_RENDER_TEMPLATE, function(TemplateEvent $event) {
            if (!in_array($event->template, ['settings/fields/_edit.twig', 'settings/fields/_edit'], true)) {
                return;
            }

            $data = $this->settingsData($event->variables['field'] ?? null);
            if ($data === null) {
                return;
            }

            Craft::$app->getView()->registerAssetBundle(SettingsAsset::class);

            $event->output .= Html::tag('div', '', [
                'class' => 'site-options-data',
                'hidden' => true,
                'data' => ['site-options' => $data],
            ]);
        });
    }

    private function settingsData(mixed $field): ?array
    {
        $groups = [];
        $siteCount = 0;
        foreach (Craft::$app->getSites()->getAllGroups() as $group) {
            $sites = [];
            foreach ($group->getSites() as $site) {
                $sites[] = ['uid' => $site->uid, 'name' => Craft::t('site', $site->getName())];
            }
            if ($sites) {
                $groups[] = ['name' => Craft::t('site', $group->getName()), 'sites' => $sites];
                $siteCount += count($sites);
            }
        }

        if ($siteCount < 2) {
            return null;
        }

        $optionTypes = [];
        foreach (Craft::$app->getFields()->getAllFieldTypes() as $class) {
            if (is_subclass_of($class, BaseOptionsField::class)) {
                $optionTypes[] = Html::id($class);
            }
        }

        return [
            'values' => (object)($field instanceof BaseOptionsField ? self::siteOptions($field) : []),
            'optionTypes' => $optionTypes,
            'groups' => $groups,
        ];
    }

    /**
     * @return string[]
     */
    private static function optionValues(BaseOptionsField $field): array
    {
        $values = [];
        foreach ($field->options as $option) {
            if (!isset($option['optgroup']) && isset($option['value'])) {
                $values[] = (string)$option['value'];
            }
        }
        return $values;
    }

    /**
     * Selected values from a normalised field value or raw POST data.
     *
     * @return string[]
     */
    private static function selectedValues(mixed $value): array
    {
        if ($value instanceof MultiOptionsFieldData) {
            $raw = [];
            foreach ($value as $option) {
                $raw[] = $option->value;
            }
        } elseif ($value instanceof SingleOptionFieldData) {
            $raw = [$value->value];
        } else {
            $raw = (array)$value;
        }

        $values = [];
        foreach ($raw as $item) {
            if ($item === null || !is_scalar($item)) {
                continue;
            }
            $item = (string)$item;
            if (str_starts_with($item, 'base64:')) {
                $item = base64_decode(StringHelper::removeLeft($item, 'base64:'));
            }
            $values[] = $item;
        }

        return $values;
    }
}
