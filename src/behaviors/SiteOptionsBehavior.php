<?php

namespace framecreative\persitefieldoptions\behaviors;

use Craft;
use craft\fields\BaseOptionsField;
use craft\helpers\Json;
use framecreative\persitefieldoptions\PerSiteFieldOptions;
use yii\base\Behavior;

/**
 * Gives options fields a `siteOptions` property.
 *
 * Format: `[siteUid => [value, value, ...]]`. A site with no key shows every option.
 * A site with a key shows only the values in its list.
 *
 * Saved values live under the plugin's own project config key (`perSiteFieldOptions.<fieldUid>`),
 * not in the field's settings, so fields still load if the plugin is disabled or removed.
 * The property is only set explicitly when the field settings form is posted.
 *
 * @property BaseOptionsField $owner
 */
class SiteOptionsBehavior extends Behavior
{
    /**
     * Null until set explicitly or read. Field layouts work with clones of each field, and Yii
     * drops behaviours (and their state) on clone, so unset values are read from project config.
     */
    private ?array $_siteOptions = null;

    private bool $_explicit = false;

    public function getSiteOptions(): array
    {
        if ($this->_siteOptions === null) {
            $uid = $this->owner->uid ?? null;
            $saved = $uid
                ? Craft::$app->getProjectConfig()->get(PerSiteFieldOptions::CONFIG_KEY . ".$uid")
                : null;
            $this->_siteOptions = self::normalize($saved);
        }

        return $this->_siteOptions;
    }

    public function setSiteOptions(mixed $value): void
    {
        $this->_siteOptions = self::normalize($value);
        $this->_explicit = true;
    }

    /**
     * Whether the value was posted with the field settings (and so should be saved).
     */
    public function getIsExplicit(): bool
    {
        return $this->_explicit;
    }

    /**
     * Drops values that are no longer in the field's main options, and sites that no longer exist.
     */
    public function pruneSiteOptions(): void
    {
        $values = [];
        foreach ($this->owner->options as $option) {
            if (!isset($option['optgroup']) && isset($option['value'])) {
                $values[(string)$option['value']] = true;
            }
        }

        $siteUids = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $siteUids[$site->uid] = true;
        }

        $pruned = [];
        foreach ($this->getSiteOptions() as $siteUid => $list) {
            if (isset($siteUids[$siteUid])) {
                $pruned[$siteUid] = array_values(array_filter($list, fn(string $value) => isset($values[$value])));
            }
        }

        $this->_siteOptions = $pruned;
    }

    public static function normalize(mixed $value): array
    {
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $siteUid => $values) {
            if (!is_string($siteUid) || !is_array($values)) {
                continue;
            }
            $values = array_filter($values, fn($v) => is_scalar($v));
            $normalized[$siteUid] = array_values(array_unique(array_map('strval', $values)));
        }

        return $normalized;
    }
}
