<?php

namespace framecreative\persitefieldoptions\web\assets\settings;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

class SettingsAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class];
        $this->js = ['settings.js'];
        $this->css = ['settings.css'];

        parent::init();
    }
}
