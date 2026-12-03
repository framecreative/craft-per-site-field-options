/**
 * Per-Site Field Options: adds a site selector under an options field's main options table.
 *
 * The option list for each site is read live from the main table, so new, renamed and
 * removed options show up without saving the field first.
 *
 * Posts `<namespace>[siteOptions]` as JSON: {siteUid: [value, ...]}.
 * A site with no key shows all options.
 */
(function () {
  'use strict';

  if (window.SiteOptionsSettings) {
    return;
  }
  window.SiteOptionsSettings = true;

  // e.g. types[craft-fields-Dropdown][options][0][value], with any outer namespace in front
  var VALUE_NAME = /^(.*types\]?\[([^\]]+)\])\[options\]\[[^\]]+\]\[value\]$/;
  var uid = 0;

  function t(message) {
    return window.Craft && Craft.t ? Craft.t('per-site-field-options', message) : message;
  }

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (key) {
      if (key === 'text') {
        node.textContent = attrs[key];
      } else if (key === 'className') {
        node.className = attrs[key];
      } else {
        node.setAttribute(key, attrs[key]);
      }
    });
    (children || []).forEach(function (child) {
      node.appendChild(child);
    });
    return node;
  }

  function readData(table) {
    var scope = table.closest('form') || document;
    var dataEl = scope.querySelector('.site-options-data') || document.querySelector('.site-options-data');
    if (!dataEl) {
      return null;
    }
    try {
      return JSON.parse(dataEl.getAttribute('data-site-options'));
    } catch (e) {
      return null;
    }
  }

  function SiteOptionsUi(table, namespace, data) {
    var self = this;

    this.table = table;
    this.groups = data.groups;
    this.sites = [];
    data.groups.forEach(function (group) {
      self.sites = self.sites.concat(group.sites);
    });
    this.siteUid = this.sites[0].uid;
    // Kept when switching between option field types; values not in the new table aren't posted
    this.siteOptions = JSON.parse(JSON.stringify(data.values || {}));
    this.lastValues = new WeakMap();

    this.build(namespace);
    this.render();

    var scheduled = false;
    function schedule() {
      if (scheduled) {
        return;
      }
      scheduled = true;
      // Run after Craft's own handlers (e.g. label → value autopopulate)
      setTimeout(function () {
        scheduled = false;
        self.render();
      }, 0);
    }

    table.addEventListener('input', schedule);
    table.addEventListener('change', schedule);
    new MutationObserver(schedule).observe(table, {childList: true, subtree: true});

    var form = table.closest('form');
    if (form) {
      form.addEventListener('submit', function () {
        self.render();
      }, true);
    }

    // Going back to the page restores the site <select> without firing `change`, so the
    // panel would still show the first site. Adopt the restored site and redraw.
    window.addEventListener('pageshow', function () {
      var restored = self.select.value;
      var known = self.sites.some(function (site) {
        return site.uid === restored;
      });
      if (known) {
        self.siteUid = restored;
      }
      self.render();
    });
  }

  SiteOptionsUi.prototype.build = function (namespace) {
    var self = this;

    this.select = el('select');
    this.select.addEventListener('change', function () {
      self.siteUid = self.select.value;
      self.render();
    });

    var labelId = 'site-options-' + (++uid);
    var switchButton = el('button', {
      type: 'button',
      className: 'lightswitch',
      role: 'switch',
      'aria-checked': 'false',
      'aria-labelledby': labelId,
    }, [
      el('div', {className: 'lightswitch-container'}, [el('div', {className: 'handle'})]),
    ]);
    var switchLabel = el('label', {id: labelId, text: t('Use its own list of options')});

    this.panel = el('div', {className: 'site-options-panel'});
    this.hidden = el('input', {type: 'hidden', name: namespace + '[siteOptions]', autocomplete: 'off'});

    this.container = el('div', {className: 'field site-options'}, [
      el('div', {className: 'heading'}, [el('label', {text: t('Site options')})]),
      el('div', {className: 'instructions'}, [
        el('p', {text: t('Every site shows all options unless it has its own list.')}),
      ]),
      el('div', {className: 'input'}, [
        el('div', {className: 'select'}, [this.select]),
        el('div', {className: 'site-options-toggle'}, [switchButton, switchLabel]),
        this.panel,
      ]),
      this.hidden,
    ]);

    var field = this.table.closest('.field') || this.table;
    field.parentNode.insertBefore(this.container, field.nextSibling);

    this.lightswitch = new Craft.LightSwitch(switchButton, {
      onChange: function () {
        self.setOwnList(self.lightswitch.on);
      },
    });

    switchLabel.addEventListener('click', function () {
      if (self.lightswitch.on) {
        self.lightswitch.turnOff();
      } else {
        self.lightswitch.turnOn();
      }
    });
  };

  SiteOptionsUi.prototype.setOwnList = function (on) {
    var hasList = !!this.siteOptions[this.siteUid];
    if (on === hasList) {
      return;
    }
    if (on) {
      // Start from the full list; untick what this site shouldn't show
      this.siteOptions[this.siteUid] = this.currentValues.slice();
    } else {
      delete this.siteOptions[this.siteUid];
    }
    this.render();
  };

  SiteOptionsUi.prototype.readRows = function () {
    var rows = [];
    this.table.querySelectorAll('tbody tr').forEach(function (tr) {
      var valueInput = tr.querySelector('[name$="][value]"]');
      var labelInput = tr.querySelector('[name$="][label]"]');
      var optgroupInput = tr.querySelector('input[type="checkbox"][name$="[isOptgroup]"]');
      rows.push({
        tr: tr,
        isOptgroup: !!(optgroupInput && optgroupInput.checked),
        label: labelInput ? labelInput.value : '',
        value: valueInput ? valueInput.value : '',
      });
    });
    return rows;
  };

  // Carry site selections across when an option's value is edited
  SiteOptionsUi.prototype.syncRenames = function (rows) {
    var self = this;
    rows.forEach(function (row) {
      var previous = self.lastValues.get(row.tr);
      if (previous !== undefined && previous !== row.value && !row.isOptgroup) {
        Object.keys(self.siteOptions).forEach(function (siteUid) {
          var list = self.siteOptions[siteUid];
          var index = list.indexOf(previous);
          if (index === -1) {
            return;
          }
          if (list.indexOf(row.value) === -1) {
            list[index] = row.value;
          } else {
            list.splice(index, 1);
          }
        });
      }
      self.lastValues.set(row.tr, row.value);
    });
  };

  SiteOptionsUi.prototype.render = function () {
    var self = this;
    var rows = this.readRows();
    this.syncRenames(rows);

    var options = rows.filter(function (row) {
      return !row.isOptgroup && (row.value !== '' || row.label !== '');
    });
    var values = options.map(function (row) {
      return row.value;
    });
    this.currentValues = values;

    this.renderSelect();
    this.renderSwitch();
    this.renderPanel(rows, values);

    // Only post values that still exist in the main list
    var posted = {};
    Object.keys(this.siteOptions).forEach(function (siteUid) {
      posted[siteUid] = self.siteOptions[siteUid].filter(function (value) {
        return values.indexOf(value) !== -1;
      });
    });
    this.hidden.value = JSON.stringify(posted);
  };

  SiteOptionsUi.prototype.renderSelect = function () {
    var self = this;
    this.select.innerHTML = '';

    this.groups.forEach(function (group) {
      var parent = self.select;
      if (self.groups.length > 1) {
        parent = el('optgroup', {label: group.name});
        self.select.appendChild(parent);
      }
      group.sites.forEach(function (site) {
        var label = site.name;
        if (self.siteOptions[site.uid]) {
          label += ' — ' + t('own list');
        }
        var option = el('option', {value: site.uid, text: label});
        if (site.uid === self.siteUid) {
          option.selected = true;
        }
        parent.appendChild(option);
      });
    });
  };

  // Match the switch to the selected site without firing its change handler
  SiteOptionsUi.prototype.renderSwitch = function () {
    var hasList = !!this.siteOptions[this.siteUid];
    if (hasList && !this.lightswitch.on) {
      this.lightswitch.turnOn(true);
    } else if (!hasList && this.lightswitch.on) {
      this.lightswitch.turnOff(true);
    }
  };

  SiteOptionsUi.prototype.renderPanel = function (rows, values) {
    var self = this;
    var siteUid = this.siteUid;
    var list = this.siteOptions[siteUid];

    this.panel.innerHTML = '';

    if (!list) {
      this.panel.appendChild(el('p', {className: 'light', text: t('This site shows all options.')}));
      return;
    }

    var ul = el('ul', {className: 'site-options-list'});
    rows.forEach(function (row) {
      if (row.isOptgroup) {
        ul.appendChild(el('li', {className: 'site-options-optgroup', text: row.label}));
        return;
      }
      if (row.value === '' && row.label === '') {
        return;
      }

      var id = 'site-options-' + (++uid);
      var checkbox = el('input', {type: 'checkbox', className: 'checkbox', id: id, autocomplete: 'off'});
      checkbox.checked = list.indexOf(row.value) !== -1;
      checkbox.addEventListener('change', function () {
        var current = self.siteOptions[siteUid];
        var index = current.indexOf(row.value);
        if (checkbox.checked && index === -1) {
          current.push(row.value);
        } else if (!checkbox.checked && index !== -1) {
          current.splice(index, 1);
        }
        self.render();
      });

      var label = el('label', {for: id, text: row.label || row.value});
      if (row.value !== row.label) {
        label.appendChild(document.createTextNode(' '));
        label.appendChild(el('code', {text: row.value}));
      }

      ul.appendChild(el('li', {}, [checkbox, label]));
    });

    var selectAll = el('button', {type: 'button', className: 'btn small', text: t('Select all')});
    selectAll.addEventListener('click', function () {
      self.siteOptions[siteUid] = values.slice();
      self.render();
    });

    var selectNone = el('button', {type: 'button', className: 'btn small', text: t('Select none')});
    selectNone.addEventListener('click', function () {
      self.siteOptions[siteUid] = [];
      self.render();
    });

    this.panel.appendChild(ul);
    this.panel.appendChild(el('div', {className: 'site-options-actions'}, [selectAll, selectNone]));
  };

  function scan() {
    document.querySelectorAll('table.editable').forEach(function (table) {
      if (table.hasAttribute('data-site-options-bound')) {
        return;
      }
      var input = table.querySelector('[name$="][value]"]');
      var match = input && input.name.match(VALUE_NAME);
      if (!match) {
        return;
      }
      var data = readData(table);
      if (!data || data.optionTypes.indexOf(match[2]) === -1) {
        return;
      }
      table.setAttribute('data-site-options-bound', '1');
      new SiteOptionsUi(table, match[1], data);
    });
  }

  // The settings are swapped in by AJAX when the field type changes, and slideouts load later
  var pending = false;
  new MutationObserver(function () {
    if (pending) {
      return;
    }
    pending = true;
    setTimeout(function () {
      pending = false;
      scan();
    }, 50);
  }).observe(document.body, {childList: true, subtree: true});

  scan();
})();
