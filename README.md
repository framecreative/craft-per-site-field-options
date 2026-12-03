# Per-Site Field Options

Craft 5 plugin. Lets each site show a subset of an options field's main list.

Works on every field extending `craft\fields\BaseOptionsField` (Dropdown, Radio Buttons, Checkboxes, Multi-select, Button Group). Field types are not changed.

## Install

Add the repository and require the package:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/framecreative/craft-per-site-field-options"
    }
]
```

```bash
composer require framecreative/craft-per-site-field-options:^1.0
php craft plugin/install per-site-field-options
```

## Use

In a field's settings, under the options table, choose a site and turn on "Use its own list of options". That site then shows only the ticked options. Sites without their own list show all options.

The site lists read the options table live, so new and renamed options appear without saving first. New options added to the main list are not ticked on sites that have their own list.

## Storage

Saved under the plugin's own project config key, not in the field's settings, so field config stays standard Craft:

```yaml
perSiteFieldOptions:
  <fieldUid>:
    <siteUid>: [red, blue]
```

Written when the field is saved, and only when at least one site has its own list. Removed when the field is deleted or changed to a type without options.

## Behaviour

- **Editor input:** filtered to the element's site. A value already saved on the element stays visible even if the site no longer allows it.
- **Validation:** on the live scenario only (same as Craft's required check), a value from the main list that the site doesn't allow is an error. Custom option values are not checked.
- **Templates:** `entry.field.options` still returns the full main list.

## Removing the plugin

Disabling or removing the plugin leaves fields working with their full option lists. The `perSiteFieldOptions` key stays in project config and is ignored. Uninstalling through Craft removes it.
