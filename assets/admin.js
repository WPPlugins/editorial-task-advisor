document.addEventListener('DOMContentLoaded', function () {
  // Server-provided, per-request display language is authoritative for every
  // dynamic component. No navigator/WordPress locale or cached DOM dictionary.
  function uiMessage(key) {
    var messages = typeof MARRAdmin !== 'undefined' && MARRAdmin.messages;
    if (!messages || typeof messages[key] !== 'string') throw new Error('AED_LOCALE_MESSAGE_MISSING:' + key);
    return messages[key];
  }
  function uiFormat(key) {
    var values = Array.prototype.slice.call(arguments, 1);
    var index = 0;
    return uiMessage(key).replace(/%%|%(?:\d+\$)?[sd]/g, function (token) {
      if (token === '%%') return '%';
      var positional = token.match(/^%(\d+)\$/);
      var value = values[positional ? Number(positional[1]) - 1 : index++];
      return value == null ? '' : String(value);
    });
  }
  function uiCount(key, value) {
    var messages = typeof MARRAdmin !== 'undefined' && MARRAdmin.messages;
    var countKey = key + (Number(value) === 1 ? 'One' : 'Many');
    return uiFormat(messages && typeof messages[countKey] === 'string' ? countKey : key, value);
  }
  var numberLocale = typeof MARRAdmin !== 'undefined' && MARRAdmin.uiLocale === 'ja' ? 'ja-JP' : 'en-US';
  // Native focus scrolling can put the first line of an owned control behind
  // WordPress's admin bar. Correct only the focused product element, after
  // that native scroll; do not change the host bar or browser input behavior.
  function keepOwnedFocusVisible() {
    var control = document.activeElement;
    if (!control || !control.closest || !control.closest('.marr-wrap') || control.closest('[data-marr-subnav-dropdown]')) return;
    var box = control.getBoundingClientRect();
    if (!box.width || !box.height) return;
    var viewport = window.visualViewport;
    var viewportTop = viewport ? viewport.offsetTop : 0;
    var viewportHeight = viewport ? viewport.height : (document.documentElement.clientHeight || window.innerHeight);
    var top = viewportTop + 8;
    var bottom = viewportTop + viewportHeight - 8;
    var adminbar = document.getElementById('wpadminbar');
    if (adminbar) {
      var bar = adminbar.getBoundingClientRect();
      if (bar.height > 0 && bar.top <= viewportTop + 1 && bar.bottom > viewportTop) top = Math.max(top, bar.bottom + 8);
    }
    var delta = box.top < top ? box.top - top : (box.height < bottom - top && box.bottom > bottom ? box.bottom - bottom : 0);
    if (delta) window.scrollBy({top:delta, left:0, behavior:'instant'});
  }
  var ownedFocusFrame = null;
  function queueOwnedFocusVisibility() {
    if (ownedFocusFrame !== null) return;
    var schedule = window.requestAnimationFrame || function (callback) { return window.setTimeout(callback, 0); };
    ownedFocusFrame = schedule(function () { ownedFocusFrame = null; keepOwnedFocusVisible(); });
  }
  document.addEventListener('focusin', function (event) {
    if (event.target && event.target.closest && event.target.closest('.marr-wrap')) queueOwnedFocusVisibility();
  });
  window.addEventListener('resize', queueOwnedFocusVisibility);
  if (window.visualViewport) window.visualViewport.addEventListener('resize', queueOwnedFocusVisibility);
  // Cross-tab/storage events are advisory. Only the nonce-protected, read-only
  // WordPress response can establish the current site/user display-language
  // epoch. Unsaved fields and browser-held File objects never enter storage.
  var localeSnapshot = typeof MARRAdmin !== 'undefined' && typeof MARRAdmin.localePreferenceEpoch === 'string' && MARRAdmin.localePreferenceEpoch && typeof MARRAdmin.localeStateKey === 'string' && MARRAdmin.localeStateKey.indexOf('aedfw:locale:') === 0 && MARRAdmin.localeStateUrl && MARRAdmin.localeStateNonce && MARRAdmin.localeStateAction ? {
    uiLocale: MARRAdmin.uiLocale, localePreferenceEpoch: MARRAdmin.localePreferenceEpoch, localeStateKey: MARRAdmin.localeStateKey
  } : null;
  var localeInvalidated = false;
  var localeRevalidation = null;
  var localeHintGeneration = 0;
  var localeLastObservedHint = localeSnapshot ? localeSnapshot.uiLocale + '\u0000' + localeSnapshot.localePreferenceEpoch : '';
  var localeLastStoredHint = '';
  var localeReloadRequested = false;
  function ownedInputValue(field) {
    if (field.type === 'file') return Array.prototype.map.call(field.files || [], function (file) { return [file.name, file.size, file.type, file.lastModified].join('\u0000'); }).join('\u0001');
    if (field.type === 'checkbox' || field.type === 'radio') return field.checked;
    if (field.multiple && field.options) return Array.prototype.filter.call(field.options, function (option) { return option.selected; }).map(function (option) { return option.value; }).join('\u0000');
    return field.value;
  }
  // Navigation safety is broader than UI/action ownership: a page reload can
  // discard another plugin's form, an unnamed field, or an opaque frame. Keep
  // these snapshots and touched/detached references only in document memory.
  var pageSafetyValues = new WeakMap();
  var pageSafetyTouched = new Set();
  function nativePageSafetyField(field) { return /^(INPUT|TEXTAREA|SELECT)$/.test(field.tagName || ''); }
  function pageSafetyField(field) {
    return !/^(hidden|submit|button|reset)$/i.test(field.type || '') && (nativePageSafetyField(field) || (field.hasAttribute('contenteditable') && field.getAttribute('contenteditable').toLowerCase() !== 'false'));
  }
  function pageSafetyFields() {
    return Array.prototype.slice.call(document.querySelectorAll('input,textarea,select,[contenteditable]')).filter(pageSafetyField);
  }
  function pageSafetyValue(field) {
    if (field.type === 'file') return Array.prototype.slice.call(field.files || []);
    if (!nativePageSafetyField(field) && field.hasAttribute('contenteditable')) return field.textContent;
    return ownedInputValue(field);
  }
  function samePageSafetyValue(field, previous) {
    var current = pageSafetyValue(field);
    if (field.type === 'file') return previous.length === current.length && previous.every(function (file, index) { return file === current[index]; });
    return previous === current;
  }
  function snapshotPageSafety(form) {
    pageSafetyFields().forEach(function (field) {
      if (!form || field.form === form || (field.closest && field.closest('form') === form)) {
        pageSafetyValues.set(field, pageSafetyValue(field));
        if (form) pageSafetyTouched.delete(field);
        else if (field.type === 'file' && field.files && field.files.length) pageSafetyTouched.add(field);
      }
    });
  }
  function safePageReload(excludedField) {
    if (document.querySelector('iframe')) return false;
    if (Array.from(pageSafetyTouched).some(function (field) { return field !== excludedField; })) return false;
    return !pageSafetyFields().some(function (field) { return field !== excludedField && ((field.type === 'file' && field.files && field.files.length) || !pageSafetyValues.has(field) || !samePageSafetyValue(field, pageSafetyValues.get(field))); });
  }
  snapshotPageSafety();
  if (typeof MutationObserver === 'function' && document.body) {
    new MutationObserver(function () {
      pageSafetyFields().forEach(function (field) {
        // A newly mounted empty/saved form establishes its initial baseline;
        // never replace an existing baseline or clear a touched/detached field.
        if (!pageSafetyValues.has(field)) {
          pageSafetyValues.set(field, pageSafetyValue(field));
          if (field.type === 'file' && field.files && field.files.length) pageSafetyTouched.add(field);
        }
      });
    }).observe(document.body, {childList:true, subtree:true});
  }
  ['input', 'change'].forEach(function (type) {
    document.addEventListener(type, function (event) {
      var field = event.target;
      if (field && field.matches && field.matches('input,textarea,select,[contenteditable]') && pageSafetyField(field)) pageSafetyTouched.add(field);
    }, true);
  });
  var pageReloadSafety = window.AEDFWPageReloadSafety;
  if (!pageReloadSafety || typeof pageReloadSafety.register !== 'function' || typeof pageReloadSafety.canReload !== 'function') {
    var reloadGuards = Object.create(null);
    pageReloadSafety = window.AEDFWPageReloadSafety = {
      register: function (name, guard) { reloadGuards[name] = guard; },
      canReload: function (excludedField) { return Object.keys(reloadGuards).every(function (name) { try { return reloadGuards[name](excludedField) === true; } catch (e) { return false; } }); }
    };
  }
  pageReloadSafety.register('admin', safePageReload);
  var languageForm = document.querySelector('.marr-ui-language-switcher');
  var languageSelect = languageForm && languageForm.querySelector('[name="marr_ui_language"]');
  var savedLanguagePreference = languageSelect && languageSelect.value;
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.closest || !form.closest('.marr-wrap')) return;
    if (form === languageForm && !pageReloadSafety.canReload(languageSelect)) {
      event.preventDefault();
      if (languageSelect) languageSelect.value = savedLanguagePreference;
      showLocaleRefreshNotice(false, 'localeSwitchUnsaved', true);
      return;
    }
    // Other submit/validation listeners can cancel after this listener. Only a
    // validated, uncancelled submission releases the submitted form's snapshot;
    // values in sibling forms remain protected.
    Promise.resolve().then(function () {
      if (!event.defaultPrevented && (!form.checkValidity || form.checkValidity())) snapshotPageSafety(form);
    });
  });
  function reloadLocalePage() { if (!localeReloadRequested) { localeReloadRequested = true; window.location.reload(); } }
  function reloadLocaleAutomatically() {
    if (pageReloadSafety.canReload()) { if (localeSnapshot) reloadLocalePage(); else window.location.reload(); }
    else showLocaleRefreshNotice(false, document.querySelector('iframe') ? 'localeFramePending' : undefined);
  }
  function showLocaleRefreshNotice(failed, messageKey, focusNotice) {
    var wrap = document.querySelector('.marr-wrap');
    if (!wrap) return;
    var notice = wrap.querySelector('[data-marr-locale-refresh-notice]');
    if (!notice) {
      notice = document.createElement('div'); notice.className = 'notice notice-warning inline marr-locale-refresh-notice'; notice.setAttribute('data-marr-locale-refresh-notice', ''); notice.setAttribute('role', 'status'); notice.setAttribute('aria-live', 'polite');
      var message = document.createElement('p'); notice.appendChild(message);
      var reload = document.createElement('button'); reload.type = 'button'; reload.className = 'button'; reload.setAttribute('data-marr-locale-refresh', ''); reload.textContent = uiMessage('localeReload'); reload.addEventListener('click', reloadLocalePage); notice.appendChild(reload);
      wrap.insertBefore(notice, wrap.firstChild);
    }
    notice.querySelector('p').textContent = uiMessage(messageKey || (failed ? 'localeRecheckFailed' : 'localeChangedUnsaved'));
    notice.querySelector('[data-marr-locale-refresh]').hidden = messageKey === 'localeSwitchUnsaved';
    if (focusNotice) { notice.setAttribute('tabindex', '-1'); notice.focus(); }
  }
  function validLocaleSignal(value) { return value && (value.locale === 'ja' || value.locale === 'en_US') && typeof value.epoch === 'string' && value.epoch; }
  function storedLocaleSignal() { try { var value = window.localStorage.getItem(localeSnapshot.localeStateKey); return value ? JSON.parse(value) : null; } catch (e) { return null; } }
  function publishLocaleSignal(state) { localeLastStoredHint = state.uiLocale + '\u0000' + state.localePreferenceEpoch; try { window.localStorage.setItem(state.localeStateKey, JSON.stringify({locale: state.uiLocale, epoch: state.localePreferenceEpoch})); } catch (e) {} }
  function observeLocaleHint(signal) {
    if (!validLocaleSignal(signal)) return localeRevalidation || Promise.resolve(!localeInvalidated);
    var signature = signal.locale + '\u0000' + signal.epoch;
    if (signature !== localeLastObservedHint) {
      localeLastObservedHint = signature;
      localeHintGeneration++;
      return revalidateLocale();
    }
    return localeRevalidation || Promise.resolve(!localeInvalidated);
  }
  function observeStoredLocaleHint(signal) {
    if (validLocaleSignal(signal)) {
      var signature = signal.locale + '\u0000' + signal.epoch;
      if (signature !== localeLastStoredHint) { localeLastStoredHint = signature; return observeLocaleHint(signal); }
    }
    return localeRevalidation || Promise.resolve(!localeInvalidated);
  }
  function requestFreshLocaleState() { localeHintGeneration++; return revalidateLocale(); }
  function revalidateLocale() {
    if (!localeSnapshot) return Promise.resolve(true);
    if (localeRevalidation) return localeRevalidation;
    var requestedGeneration = localeHintGeneration;
    var body = new URLSearchParams(); body.set('action', MARRAdmin.localeStateAction); body.set('_ajax_nonce', MARRAdmin.localeStateNonce);
    localeRevalidation = fetch(MARRAdmin.localeStateUrl, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body:body.toString()})
      .then(function (response) { return response.json(); })
      .then(function (payload) {
        // A newer hint/focus/restore supersedes this request. Its old state must
        // neither publish to other tabs nor unblock any waiting DOM paint.
        if (requestedGeneration !== localeHintGeneration) return null;
        var state = payload && payload.success && payload.data;
        if (!state || (state.uiLocale !== 'ja' && state.uiLocale !== 'en_US') || typeof state.localePreferenceEpoch !== 'string' || !state.localePreferenceEpoch || state.localeStateKey !== localeSnapshot.localeStateKey) throw new Error('AED_LOCALE_STATE_INVALID');
        localeLastObservedHint = state.uiLocale + '\u0000' + state.localePreferenceEpoch;
        publishLocaleSignal(state);
        if (state.uiLocale === localeSnapshot.uiLocale && state.localePreferenceEpoch === localeSnapshot.localePreferenceEpoch) {
          localeInvalidated = false;
          var previousNotice = document.querySelector('[data-marr-locale-refresh-notice]');
          if (previousNotice) previousNotice.remove();
          return true;
        }
        localeInvalidated = true;
        window.dispatchEvent(new CustomEvent('aedfw:locale-changed', {detail:{locale:state.uiLocale, epoch:state.localePreferenceEpoch}}));
        reloadLocaleAutomatically();
        return false;
      })
      .catch(function () { if (requestedGeneration !== localeHintGeneration) return null; localeInvalidated = true; showLocaleRefreshNotice(true); return false; })
      .then(function (current) {
        localeRevalidation = null;
        // Keep the original waiters chained to the newest authoritative read,
        // rather than treating a discarded old response as confirmation.
        if (requestedGeneration !== localeHintGeneration) return revalidateLocale();
        return current;
      });
    return localeRevalidation;
  }
  function currentLocaleBeforePaint() {
    if (!localeSnapshot) return Promise.resolve(true);
    var signal = storedLocaleSignal();
    if (validLocaleSignal(signal)) return observeStoredLocaleHint(signal);
    if (localeRevalidation) return localeRevalidation;
    return Promise.resolve(!localeInvalidated);
  }
  if (localeSnapshot) {
    window.addEventListener('storage', function (event) {
      if (event.key !== localeSnapshot.localeStateKey || !event.newValue) return;
      var signal; try { signal = JSON.parse(event.newValue); } catch (e) { return; }
      if (validLocaleSignal(signal)) observeStoredLocaleHint(signal);
    });
    window.addEventListener('aedfw:locale-changed', function (event) {
      var signal = event.detail;
      if (validLocaleSignal(signal)) observeLocaleHint(signal);
    });
    window.addEventListener('focus', requestFreshLocaleState);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') requestFreshLocaleState(); });
    var initialSignal = storedLocaleSignal();
    if (validLocaleSignal(initialSignal) && (initialSignal.locale !== localeSnapshot.uiLocale || initialSignal.epoch !== localeSnapshot.localePreferenceEpoch)) observeStoredLocaleHint(initialSignal);
    else publishLocaleSignal(localeSnapshot);
  }
  // A restored heap must be revalidated without discarding unsaved text/files.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    if (!localeSnapshot) { reloadLocaleAutomatically(); return; }
    requestFreshLocaleState().then(function (current) { if (current && pageReloadSafety.canReload()) reloadLocalePage(); });
  });
  function openDetailsForHash() {
    if (!window.location.hash) return;
    var rawId = window.location.hash.replace(/^#/, '');
    var id = rawId;
    try { id = decodeURIComponent(rawId); } catch (e) {}
    var target = document.getElementById(id);
    if (!target) return;

    function openAncestors(node) {
      var current = node;
      while (current) {
        if (current.tagName && current.tagName.toLowerCase() === 'details') current.open = true;
        current = current.parentElement;
      }
    }

    openAncestors(target);
    if (target.tagName && target.tagName.toLowerCase() === 'details') {
      target.open = true;
    } else {
      for (var i = 0; i < target.children.length; i += 1) {
        if (target.children[i].tagName && target.children[i].tagName.toLowerCase() === 'details') {
          target.children[i].open = true;
          break;
        }
      }
    }
    if (window.requestAnimationFrame && target.scrollIntoView) {
      window.requestAnimationFrame(function () { target.scrollIntoView({block: 'start'}); });
    }
  }
  openDetailsForHash();
  window.addEventListener('hashchange', openDetailsForHash);

  // Product-owned glossary help. Keep this independent from the WordPress 7.1
  // popover helper so close, Escape, and outside-click behavior is deterministic
  // in every supported wp-admin browser.
  var termHelpItems = Array.prototype.slice.call(document.querySelectorAll('[data-marr-term-help]'));
  if (termHelpItems.length) {
    function resetTermHelpPosition(bubble) {
      if (!bubble) return;
      ['max-width', 'left', 'right', 'transform'].forEach(function (name) { bubble.style.removeProperty(name); });
      if (!bubble.getAttribute('style')) bubble.removeAttribute('style');
    }
    function positionTermHelp(item) {
      var bubble = item.querySelector('[data-marr-term-help-bubble]');
      if (!bubble || bubble.hidden) return;
      resetTermHelpPosition(bubble);
      var viewportWidth = document.documentElement.clientWidth || window.innerWidth;
      var content = document.getElementById('wpcontent');
      var contentBounds = content ? content.getBoundingClientRect() : null;
      var minLeft = Math.max(12, contentBounds ? contentBounds.left + 12 : 12);
      var maxRight = Math.min(viewportWidth - 12, contentBounds ? contentBounds.right - 12 : viewportWidth - 12);
      if (maxRight <= minLeft) { minLeft = 12; maxRight = viewportWidth - 12; }
      var availableWidth = Math.max(0, maxRight - minLeft);
      var bounds = bubble.getBoundingClientRect();
      if (bounds.width > availableWidth) {
        var computedWidth = parseFloat(window.getComputedStyle(bubble).width);
        var extraWidth = Number.isFinite(computedWidth) ? Math.max(0, bounds.width - computedWidth) : 0;
        bubble.style.maxWidth = Math.max(0, availableWidth - extraWidth) + 'px';
        bounds = bubble.getBoundingClientRect();
      }
      if (bounds.left < minLeft || bounds.right > maxRight) {
        var shift = Math.max(minLeft - bounds.left, Math.min(0, maxRight - bounds.right));
        var parentBounds = item.getBoundingClientRect();
        bubble.style.left = (bounds.left + shift - parentBounds.left) + 'px';
        bubble.style.right = 'auto';
        bubble.style.transform = 'none';
      }
    }
    var termHelpPositionFrame = 0;
    function scheduleTermHelpPosition() {
      if (termHelpPositionFrame) return;
      termHelpPositionFrame = window.requestAnimationFrame(function () {
        termHelpPositionFrame = 0;
        termHelpItems.forEach(function (item) { positionTermHelp(item); });
      });
    }
    window.addEventListener('resize', function () {
      termHelpItems.forEach(function (item) {
        var bubble = item.querySelector('[data-marr-term-help-bubble]');
        if (bubble && !bubble.hidden) closeTermHelp(item, bubble.contains(document.activeElement));
      });
    });
    window.addEventListener('scroll', scheduleTermHelpPosition, true);
    function closeTermHelp(item, returnFocus) {
      if (!item) return;
      var toggle = item.querySelector('[data-marr-term-help-toggle]');
      var bubble = item.querySelector('[data-marr-term-help-bubble]');
      if (bubble) { bubble.hidden = true; resetTermHelpPosition(bubble); }
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'false');
        if (returnFocus) toggle.focus();
      }
    }
    function closeOtherTermHelp(current) {
      termHelpItems.forEach(function (item) { if (item !== current) closeTermHelp(item, false); });
    }
    termHelpItems.forEach(function (item) {
      var toggle = item.querySelector('[data-marr-term-help-toggle]');
      var bubble = item.querySelector('[data-marr-term-help-bubble]');
      var close = item.querySelector('[data-marr-term-help-close]');
      if (!toggle || !bubble || !close) return;
      toggle.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        var opening = bubble.hidden;
        closeOtherTermHelp(item);
        bubble.hidden = !opening;
        toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (opening) { positionTermHelp(item); close.focus(); }
        else resetTermHelpPosition(bubble);
      });
      close.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        closeTermHelp(item, true);
      });
    });
    document.addEventListener('click', function (event) {
      termHelpItems.forEach(function (item) { if (!item.contains(event.target)) closeTermHelp(item, false); });
    });
    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') return;
      var openItem = termHelpItems.find(function (item) {
        var bubble = item.querySelector('[data-marr-term-help-bubble]');
        return bubble && !bubble.hidden;
      });
      if (openItem) { event.preventDefault(); closeTermHelp(openItem, true); }
    });
  }
  var screenValue = document.getElementById('marr-screen-option-value');
  var screenChoices = Array.prototype.slice.call(document.querySelectorAll('input[name="marr_display_choice"]'));
  if (screenValue && screenChoices.length) {
    screenChoices.forEach(function (choice) {
      choice.addEventListener('change', function () {
        if (choice.checked) screenValue.value = choice.value;
      });
    });
  }

  var tabs = document.querySelector('[data-marr-settings-tabs]');
  if (tabs) {
    var buttons = Array.prototype.slice.call(tabs.querySelectorAll('[data-marr-settings-target]'));
    var sections = Array.prototype.slice.call(document.querySelectorAll('[data-marr-settings-section]'));
    var returnSection = document.getElementById('marr-return-settings-section');
    var returnAnchor = document.getElementById('marr-return-anchor');

    if (returnAnchor && window.location.hash) {
      returnAnchor.value = window.location.hash.replace(/^#/, '');
    }
    tabs.setAttribute('role', 'tablist');
    function selectSettingsTab(button, updateLocation) {
      var target = button.getAttribute('data-marr-settings-target');
      buttons.forEach(function (item) {
        var active = item === button;
        item.classList.toggle('is-active', active);
        item.setAttribute('aria-selected', active ? 'true' : 'false');
        item.setAttribute('tabindex', active ? '0' : '-1');
      });
      sections.forEach(function (section) {
        var active = section.getAttribute('data-marr-settings-section') === target;
        section.classList.toggle('is-active', active);
        section.hidden = !active;
      });
      if (!updateLocation) return;
      if (returnSection) returnSection.value = target;
      if (returnAnchor) returnAnchor.value = '';
      if (window.history && window.history.replaceState) {
        var url = new URL(window.location.href);
        url.searchParams.set('marr_view', 'settings');
        url.searchParams.set('marr_settings_section', target);
        url.hash = '';
        window.history.replaceState({}, '', url.toString());
      }
    }
    buttons.forEach(function (button) {
      var target = button.getAttribute('data-marr-settings-target');
      var section = sections.find(function (item) { return item.getAttribute('data-marr-settings-section') === target; });
      button.setAttribute('role', 'tab');
      if (!button.id) button.id = 'marr-settings-tab-' + target;
      if (section) {
        if (!section.id) section.id = 'marr-settings-section-' + target;
        button.setAttribute('aria-controls', section.id);
        section.setAttribute('role', 'tabpanel');
        section.setAttribute('aria-labelledby', button.id);
      }
      button.addEventListener('click', function () { selectSettingsTab(button, true); });
      button.addEventListener('keydown', function (event) {
        var index = buttons.indexOf(button);
        var next = index;
        if (event.key === 'ArrowRight') next = (index + 1) % buttons.length;
        else if (event.key === 'ArrowLeft') next = (index + buttons.length - 1) % buttons.length;
        else if (event.key === 'Home') next = 0;
        else if (event.key === 'End') next = buttons.length - 1;
        else return;
        event.preventDefault();
        selectSettingsTab(buttons[next], true);
        buttons[next].focus();
        if (buttons[next].scrollIntoView) {
          buttons[next].scrollIntoView({block: 'nearest', inline: 'nearest'});
        }
      });
    });
    if (buttons.length) {
      selectSettingsTab(buttons.find(function (button) { return button.getAttribute('aria-selected') === 'true'; }) || buttons[0], false);
    }
  }

  var currencySelect = document.querySelector('[data-marr-currency-select]');
  if (currencySelect && typeof MARRAdmin !== 'undefined') {
    var fx = Number(MARRAdmin.jpyPerUsd || 0);
    var currencyInputs = Array.prototype.slice.call(document.querySelectorAll('[data-marr-budget-input]'));
    var currencySymbols = Array.prototype.slice.call(document.querySelectorAll('[data-marr-currency-symbol]'));
    var equivalents = Array.prototype.slice.call(document.querySelectorAll('[data-marr-currency-equivalent]'));
    if (Number.isFinite(fx) && fx > 0 && currencyInputs.length) {
      currencySelect.dataset.currentCurrency = currencySelect.value === 'USD' ? 'USD' : 'JPY';
      function usdFrom(value, currency) {
        var numeric = Number(value);
        if (!Number.isFinite(numeric) || numeric < 0) return 0;
        return currency === 'JPY' ? numeric / fx : numeric;
      }
      currencyInputs.forEach(function (input) {
        var initialUsd = Number(input.getAttribute('data-marr-usd'));
        if (!Number.isFinite(initialUsd) || initialUsd < 0) {
          initialUsd = usdFrom(input.value, currencySelect.dataset.currentCurrency);
        }
        input.dataset.marrUsd = String(initialUsd);
        input.addEventListener('input', function () {
          input.dataset.marrUsd = String(usdFrom(input.value, currencySelect.dataset.currentCurrency));
        });
      });
      function renderCurrency(target) {
        currencyInputs.forEach(function (input, index) {
          var usd = Number(input.dataset.marrUsd || 0);
          if (!Number.isFinite(usd) || usd < 0) usd = 0;
          input.value = target === 'JPY' ? String(Math.round(usd * fx)) : usd.toFixed(2);
          input.step = target === 'JPY' ? '100' : '0.01';
          if (equivalents[index]) {
            equivalents[index].textContent = target === 'JPY' ? uiFormat('approximateUsd', usd.toFixed(2)) : uiFormat('approximateJpy', Math.round(usd * fx).toLocaleString(numberLocale));
          }
        });
        currencySymbols.forEach(function (node) { node.textContent = target === 'JPY' ? '¥' : '$'; });
        currencySelect.dataset.currentCurrency = target;
      }
      currencySelect.addEventListener('change', function () { renderCurrency(currencySelect.value === 'USD' ? 'USD' : 'JPY'); });
      Array.prototype.slice.call(document.querySelectorAll('[data-marr-budget-preset-jpy]')).forEach(function (button) {
        button.addEventListener('click', function () {
          var monthlyInput = document.querySelector('[data-marr-budget-input][data-marr-budget-kind="monthly"]');
          if (!monthlyInput) return;
          var current = currencySelect.value === 'USD' ? 'USD' : 'JPY';
          var preset = current === 'JPY' ? Number(button.getAttribute('data-marr-budget-preset-jpy') || 0) : Number(button.getAttribute('data-marr-budget-preset-usd') || 0);
          if (!Number.isFinite(preset) || preset <= 0) return;
          monthlyInput.value = current === 'JPY' ? String(Math.round(preset)) : preset.toFixed(2);
          monthlyInput.dataset.marrUsd = String(usdFrom(monthlyInput.value, current));
          renderCurrency(current);
          monthlyInput.focus();
        });
      });
    }
  }

  Array.prototype.slice.call(document.querySelectorAll('.marr-copy-social')).forEach(function (button) {
    button.addEventListener('click', function () {
      var field = document.getElementById(button.getAttribute('data-target') || '');
      if (!field) return;
      var text = field.value || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).catch(function () { field.focus(); field.select(); });
      } else {
        field.focus(); field.select();
        try { document.execCommand('copy'); } catch (e) {}
      }
    });
  });

  document.querySelectorAll('[data-marr-copy-feedback]').forEach(function (copyFeedbackButton) {
    copyFeedbackButton.addEventListener('click', function () {
      var scope = copyFeedbackButton.closest('[data-marr-feedback-copy-scope]');
      var field = scope && scope.querySelector('[data-marr-feedback-export]');
      var status = scope && scope.querySelector('[data-marr-copy-feedback-status]');
      if (!field) return;
      function done(ok) { if (status) status.textContent = ok ? uiMessage('copySuccess') : uiMessage('copyFailure'); }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(field.value).then(function () { done(true); }).catch(function () { field.focus(); field.select(); done(false); });
      } else {
        field.focus(); field.select();
        try { done(document.execCommand('copy')); } catch (failure) { done(false); }
      }
    });
  });
  var copyDiagnosticsButton = document.querySelector('[data-marr-copy-diagnostics]');
  if (copyDiagnosticsButton) {
    copyDiagnosticsButton.addEventListener('click', function () {
      var field = document.querySelector('[data-marr-diagnostics]');
      var status = document.querySelector('[data-marr-copy-diagnostics-status]');
      if (!field) return;
      var text = field.value || field.textContent || '';
      function done(ok) {
        if (status) status.textContent = ok ? uiMessage('copySuccess') : uiMessage('copyFailure');
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { done(true); }).catch(function () {
          field.focus(); field.select(); done(false);
        });
      } else {
        field.focus(); field.select();
        try { done(document.execCommand('copy')); } catch (e) { done(false); }
      }
    });
  }


  // Optional support screenshots. Only files explicitly selected, dropped, or
  // pasted into this control are attached. No screen-capture API is used.
  var supportScreenshotInput = document.querySelector('[data-marr-support-screenshots]');
  var supportDropzone = document.querySelector('[data-marr-support-dropzone]');
  var supportPreview = document.querySelector('[data-marr-support-screenshot-preview]');
  var supportCount = document.querySelector('[data-marr-support-screenshot-count]');
  var supportStatus = document.querySelector('[data-marr-support-screenshot-status]');
  if (supportScreenshotInput && supportDropzone && supportPreview) {
    var supportScreenshots = [];
    var supportTypes = ['image/png', 'image/jpeg', 'image/webp'];
    var supportMaxBytes = 2 * 1024 * 1024;
    function syncSupportInput() {
      if (typeof DataTransfer === 'undefined') return false;
      try {
        var transfer = new DataTransfer();
        supportScreenshots.forEach(function (file) { transfer.items.add(file); });
        supportScreenshotInput.files = transfer.files;
        return true;
      } catch (error) { return false; }
    }
    function supportInputMatches(files) {
      return files.length === supportScreenshotInput.files.length && files.every(function (file, index) { return file === supportScreenshotInput.files[index]; });
    }
    function showSupportStatus(reasons) {
      if (supportStatus) {
        supportStatus.textContent = reasons.map(function (key) { return uiMessage(key); }).concat(uiCount('screenshotCount', supportScreenshots.length)).join(' ');
      }
      // Accepted attachments remain valid even if another image was rejected.
      // Report a rejected empty selection without blocking the optional form.
      var invalid = !supportScreenshots.length && reasons.some(function (key) { return key !== 'screenshotDuplicate'; });
      if (invalid) supportScreenshotInput.setAttribute('aria-invalid', 'true');
      else supportScreenshotInput.removeAttribute('aria-invalid');
    }
    function revokeSupportPreviewUrls() {
      Array.prototype.slice.call(supportPreview.querySelectorAll('[data-marr-support-object-url]')).forEach(function (node) {
        var url = node.getAttribute('data-marr-support-object-url');
        if (url) URL.revokeObjectURL(url);
      });
    }
    function renderSupportScreenshots(focusIndex) {
      revokeSupportPreviewUrls();
      supportPreview.innerHTML = '';
      supportScreenshots.forEach(function (file, index) {
        var card = document.createElement('div'); card.className = 'marr-support-screenshot-card';
        var image = document.createElement('img'); var objectUrl = URL.createObjectURL(file); image.src = objectUrl; image.alt = ''; image.setAttribute('data-marr-support-object-url', objectUrl); card.appendChild(image);
        var meta = document.createElement('div'); meta.className = 'marr-support-screenshot-meta';
        var name = document.createElement('strong'); name.setAttribute('data-aedfw-locale-preserve', 'user-content'); name.textContent = file.name; meta.appendChild(name);
        var size = document.createElement('span'); size.textContent = Math.ceil(file.size / 1024) + ' KB'; meta.appendChild(size); card.appendChild(meta);
        var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'button button-small'; remove.textContent = uiMessage('screenshotRemove');
        remove.setAttribute('data-marr-support-remove', '');
        remove.addEventListener('click', function () {
          var previous = supportScreenshots;
          supportScreenshots = supportScreenshots.filter(function (current, position) { return position !== index; });
          if (!syncSupportInput()) { supportScreenshots = previous; showSupportStatus(['screenshotAddUnavailable']); return; }
          renderSupportScreenshots(Math.min(index, supportScreenshots.length - 1));
          showSupportStatus([]);
        });
        card.appendChild(remove); supportPreview.appendChild(card);
      });
      if (supportCount) supportCount.textContent = uiCount('screenshotCount', supportScreenshots.length);
      if (typeof focusIndex === 'number') {
        var next = supportPreview.querySelectorAll('[data-marr-support-remove]')[focusIndex];
        (next || supportScreenshotInput).focus();
      }
    }
    function addSupportScreenshots(files, replace) {
      var incoming = Array.prototype.slice.call(files || []);
      var previous = supportScreenshots;
      var candidates = replace ? [] : previous.slice();
      var reasons = [];
      function reject(key) { if (reasons.indexOf(key) === -1) reasons.push(key); }
      incoming.forEach(function (file) {
        if (supportTypes.indexOf(file.type) === -1) { reject('screenshotInvalidType'); return; }
        if (file.size < 1) { reject('screenshotEmpty'); return; }
        if (file.size > supportMaxBytes) { reject('screenshotTooLarge'); return; }
        var duplicate = candidates.some(function (current) { return current.name === file.name && current.size === file.size && current.lastModified === file.lastModified; });
        if (duplicate) { reject('screenshotDuplicate'); return; }
        if (candidates.length >= 3) { reject('screenshotLimit'); return; }
        candidates.push(file);
      });
      // A rejected-only chooser action must not discard earlier valid images.
      if (replace && incoming.length && !candidates.length) candidates = previous;
      supportScreenshots = candidates;
      if (!syncSupportInput() && !supportInputMatches(candidates)) {
        reject('screenshotAddUnavailable');
        if (supportInputMatches(previous)) supportScreenshots = previous;
        else { supportScreenshotInput.value = ''; supportScreenshots = []; }
      }
      renderSupportScreenshots(); showSupportStatus(reasons);
    }
    supportScreenshotInput.addEventListener('change', function () { addSupportScreenshots(supportScreenshotInput.files, true); });
    ['dragenter', 'dragover'].forEach(function (name) { supportDropzone.addEventListener(name, function (event) { event.preventDefault(); supportDropzone.classList.add('is-dragover'); }); });
    ['dragleave', 'drop'].forEach(function (name) { supportDropzone.addEventListener(name, function (event) { event.preventDefault(); supportDropzone.classList.remove('is-dragover'); }); });
    supportDropzone.addEventListener('drop', function (event) { addSupportScreenshots(event.dataTransfer && event.dataTransfer.files, false); });
    supportDropzone.addEventListener('paste', function (event) {
      var files = event.clipboardData && event.clipboardData.files;
      if (files && files.length) { event.preventDefault(); addSupportScreenshots(files, false); }
    });
  }


  // Local, no-network navigation search for Editorial Task Advisor screens/settings.
  var adminSearch = document.querySelector('[data-marr-admin-search]');
  if (adminSearch && typeof MARRAdmin !== 'undefined' && Array.isArray(MARRAdmin.searchIndex)) {
    var searchInput = adminSearch.querySelector('[data-marr-admin-search-input]');
    var searchResults = adminSearch.querySelector('[data-marr-admin-search-results]');
    var index = MARRAdmin.searchIndex;
    function normalizeSearch(value) {
      return String(value || '').toLowerCase().normalize ? String(value || '').toLowerCase().normalize('NFKC').replace(/[\s\-_\/・＞>]+/g, ' ').trim() : String(value || '').toLowerCase().replace(/[\s\-_\/・＞>]+/g, ' ').trim();
    }
    function distance(a, b) {
      a = normalizeSearch(a); b = normalizeSearch(b);
      if (!a || !b) return Math.max(a.length, b.length);
      if (Math.abs(a.length - b.length) > 3) return 99;
      var prev = []; var curr = [];
      for (var j = 0; j <= b.length; j += 1) prev[j] = j;
      for (var i = 1; i <= a.length; i += 1) {
        curr[0] = i;
        for (j = 1; j <= b.length; j += 1) curr[j] = Math.min(curr[j - 1] + 1, prev[j] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
        prev = curr.slice();
      }
      return prev[b.length];
    }
    function scoreItem(item, query) {
      var q = normalizeSearch(query);
      if (!q) return 0;
      var label = normalizeSearch(item.label);
      var aliases = normalizeSearch(item.aliases);
      var path = normalizeSearch(item.path);
      var keywords = normalizeSearch(item.keywords);
      var tokens = q.split(' ').filter(Boolean);
      var score = 0;
      if (label === q) score += 120;
      if (aliases.split(' ').indexOf(q) !== -1) score += 105;
      if (label.indexOf(q) === 0) score += 90;
      else if (label.indexOf(q) !== -1) score += 75;
      if (aliases.indexOf(q) !== -1) score += 70;
      if (path.indexOf(q) !== -1) score += 50;
      if (keywords.indexOf(q) !== -1) score += 65;
      tokens.forEach(function (token) {
        if (label.indexOf(token) !== -1) score += 24;
        if (aliases.indexOf(token) !== -1) score += 22;
        if (keywords.indexOf(token) !== -1) score += 18;
        if (path.indexOf(token) !== -1) score += 10;
      });
      if (q.length >= 3 && q.length <= 16 && distance(q, label) <= 2) score += 35;
      return score;
    }
    function renderSearch(query) {
      var q = normalizeSearch(query);
      if (!q) { searchResults.hidden = true; searchResults.innerHTML = ''; return; }
      var matches = index.map(function (item) { return {item: item, score: scoreItem(item, q)}; }).filter(function (row) { return row.score > 0; }).sort(function (a, b) { return b.score - a.score; }).slice(0, 7);
      searchResults.innerHTML = '';
      if (!matches.length) {
        var empty = document.createElement('div'); empty.className = 'marr-admin-search-empty'; empty.textContent = uiMessage('searchEmpty'); searchResults.appendChild(empty);
      } else {
        matches.forEach(function (row) {
          var link = document.createElement('a'); link.className = 'marr-admin-search-result'; link.href = row.item.url;
          var main = document.createElement('span'); main.className = 'marr-admin-search-result-main';
          var strong = document.createElement('strong'); strong.textContent = row.item.label; main.appendChild(strong);
          var small = document.createElement('small'); small.textContent = row.item.path || ''; main.appendChild(small); link.appendChild(main);
          if (row.item.status) { var status = document.createElement('span'); status.className = 'marr-admin-search-result-status'; status.textContent = row.item.status; link.appendChild(status); }
          searchResults.appendChild(link);
        });
      }
      searchResults.hidden = false;
    }
    if (searchInput && searchResults) {
      searchInput.addEventListener('input', function () { renderSearch(searchInput.value); });
      searchInput.addEventListener('focus', function () { if (searchInput.value) renderSearch(searchInput.value); });
      searchInput.addEventListener('keydown', function (event) {
        if (event.isComposing || event.keyCode === 229) return;
        if (event.key === 'Escape') { searchResults.hidden = true; searchInput.blur(); }
        if (event.key === 'Enter') { var first = searchResults.querySelector('a'); if (first) { event.preventDefault(); window.location.href = first.href; } }
      });
      document.addEventListener('keydown', function (event) {
        var active = document.activeElement;
        var editing = active && (/^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName || '') || active.isContentEditable || (active.closest && active.closest('[role="textbox"], [role="combobox"]')));
        var slashKey = event.key === '/' || (event.code === 'Slash' && !event.shiftKey);
        if (slashKey && event.altKey && !event.ctrlKey && !event.metaKey && !event.isComposing && !editing) { event.preventDefault(); searchInput.focus(); }
      });
      document.addEventListener('click', function (event) { if (!adminSearch.contains(event.target)) searchResults.hidden = true; });
    }
  }


  // Also expose major destinations to the WordPress Command Palette when the
  // current WordPress admin provides the public commands data store.
  if (typeof MARRAdmin !== 'undefined' && Array.isArray(MARRAdmin.searchIndex) && window.wp && wp.data && wp.commands && wp.commands.store) {
    try {
      var commandDispatch = wp.data.dispatch(wp.commands.store);
      if (commandDispatch && commandDispatch.registerCommand) {
        MARRAdmin.searchIndex.forEach(function (item) {
          commandDispatch.registerCommand({
            name: 'ai-editorial-desk/' + item.id,
            label: 'Editorial Task Advisor: ' + item.label,
            searchLabel: [item.label, item.aliases || '', item.path || '', item.keywords || ''].join(' '),
            keywords: [item.aliases || '', item.keywords || ''].join(' ').split(/\s+/).filter(Boolean),
            category: 'view',
            callback: function (context) {
              window.location.href = item.url;
              if (context && typeof context.close === 'function') context.close();
            }
          });
        });
      }
    } catch (e) {}
  }

  // One-click least-privilege MCP credential provisioning. The plaintext
  // Application Password exists only in this AJAX response and the current DOM.
  var mcpPrepare = document.querySelector('[data-marr-mcp-prepare]');
  if (mcpPrepare && typeof MARRAdmin !== 'undefined' && MARRAdmin.ajaxUrl && MARRAdmin.mcpNonce) {
    var mcpStatus = document.querySelector('[data-marr-mcp-status]');
    var mcpBox = document.querySelector('[data-marr-mcp-credentials]');
    var mcpSpinner = document.querySelector('[data-marr-mcp-spinner]');
    function mcpSetStatus(text, error) { if (mcpStatus) { mcpStatus.textContent = text || ''; mcpStatus.classList.toggle('is-error', !!error); } }
    mcpPrepare.addEventListener('click', function () {
      if (localeInvalidated) { showLocaleRefreshNotice(false); return; }
      var requestLocale = localeSnapshot ? {uiLocale:localeSnapshot.uiLocale, localePreferenceEpoch:localeSnapshot.localePreferenceEpoch, localeStateKey:localeSnapshot.localeStateKey} : null;
      mcpPrepare.disabled = true;
      if (mcpSpinner) mcpSpinner.classList.add('is-active');
      mcpSetStatus(uiMessage('mcpPreparing'), false);
      var body = new URLSearchParams(); body.set('action', 'marr_prepare_mcp_credentials'); body.set('_ajax_nonce', MARRAdmin.mcpNonce);
      fetch(MARRAdmin.ajaxUrl, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'}, body: body.toString()})
        .then(function (response) { return response.json(); })
        .then(function (payload) {
          return currentLocaleBeforePaint().then(function (current) {
          if (!current || localeInvalidated) return;
          if (!payload || !payload.data || (payload.data.uiLocale !== 'ja' && payload.data.uiLocale !== 'en_US')) { var invalidLocale = new Error('AED_LOCALE_RESPONSE_INVALID'); invalidLocale.aedUiMessage = uiMessage('mcpFailure'); throw invalidLocale; }
          if (requestLocale && (payload.data.localePreferenceEpoch !== requestLocale.localePreferenceEpoch || payload.data.localeStateKey !== requestLocale.localeStateKey || payload.data.uiLocale !== requestLocale.uiLocale)) { return revalidateLocale().then(reloadLocaleAutomatically); }
          if (payload.data.uiLocale !== MARRAdmin.uiLocale) { reloadLocaleAutomatically(); return; }
          if (!payload || !payload.success || !payload.data) { var failure = new Error('AED_MCP_PREPARE_FAILED'); failure.aedUiMessage = payload && payload.data && payload.data.message ? payload.data.message : uiMessage('mcpFailure'); throw failure; }
          var values = {endpoint: payload.data.endpoint || '', username: payload.data.username || '', password: payload.data.applicationPassword || ''};
          Object.keys(values).forEach(function (key) { var field = document.querySelector('[data-marr-mcp-value="' + key + '"]'); if (field) field.value = values[key]; });
          if (mcpBox) mcpBox.hidden = false;
          var endpointNode = document.querySelector('[data-marr-mcp-endpoint]'); if (endpointNode) endpointNode.textContent = values.endpoint;
          var stateNode = document.querySelector('[data-marr-mcp-state]'); if (stateNode) stateNode.textContent = uiMessage('mcpOn');
          var checkbox = document.querySelector('input[name="mcp_external_ai_enabled"]'); if (checkbox) checkbox.checked = true;
          mcpPrepare.textContent = uiMessage('mcpButton');
          mcpSetStatus(payload.data.message || uiMessage('mcpReady'), false);
          });
        })
        .catch(function (error) { return currentLocaleBeforePaint().then(function (current) { if (current && !localeInvalidated) mcpSetStatus(error && error.aedUiMessage ? error.aedUiMessage : uiMessage('mcpFailure'), true); }); })
        .finally(function () { mcpPrepare.disabled = false; if (mcpSpinner) mcpSpinner.classList.remove('is-active'); });
    });
    Array.prototype.slice.call(document.querySelectorAll('[data-marr-copy-mcp]')).forEach(function (button) {
      button.addEventListener('click', function () {
        var key = button.getAttribute('data-marr-copy-mcp'); var field = document.querySelector('[data-marr-mcp-value="' + key + '"]'); if (!field) return;
        var done = function () { var before = button.textContent; var label = button.getAttribute('data-marr-copy-label') || uiMessage('credentialsLabel'); button.textContent = uiFormat('credentialsCopied', label); window.setTimeout(function () { button.textContent = before; }, 1600); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(field.value).then(done).catch(function () { field.focus(); field.select(); });
        else { field.focus(); field.select(); try { document.execCommand('copy'); done(); } catch (e) {} }
      });
    });
  }

});


  // Site-wide shortcuts use one explicit open state. Place the floating panel
  // inside the visible viewport after measuring the actual localized content.
  // Focusing a closed toggle never opens it, including an Escape focus return.
  var subnavItems = Array.prototype.slice.call(document.querySelectorAll('[data-marr-subnav-item]'));
  if (subnavItems.length) {
    var subnavTabStops = new WeakMap();
    var subnavOpenModes = new WeakMap();
    var subnavPositionPending = false;
    function setSubnavFocusable(dropdown, enabled) {
      Array.prototype.forEach.call(dropdown.querySelectorAll('a[href], button, input, select, textarea, [tabindex]'), function (control) {
        if (!subnavTabStops.has(control)) subnavTabStops.set(control, control.getAttribute('tabindex'));
        var original = subnavTabStops.get(control);
        if (!enabled) control.setAttribute('tabindex', '-1');
        else if (original === null) control.removeAttribute('tabindex');
        else control.setAttribute('tabindex', original);
      });
      dropdown.inert = !enabled;
      dropdown.setAttribute('aria-hidden', enabled ? 'false' : 'true');
    }
    function positionSubnavItem(item) {
      var dropdown = item.querySelector('[data-marr-subnav-dropdown]');
      if (!dropdown || dropdown.hidden) return;
      // Measuring an unclamped panel can reset its native scroll position.
      // Preserve it across real viewport/ancestor changes so Tab focus and
      // manually scrolled destinations remain in the same part of the menu.
      var previousScrollTop = dropdown.scrollTop;
      var viewport = window.visualViewport;
      var viewportLeft = viewport ? viewport.offsetLeft : 0;
      var viewportTop = viewport ? viewport.offsetTop : 0;
      var viewportWidth = viewport ? viewport.width : (document.documentElement.clientWidth || window.innerWidth);
      var viewportHeight = viewport ? viewport.height : (document.documentElement.clientHeight || window.innerHeight);
      var leftEdge = viewportLeft + 8;
      var rightEdge = viewportLeft + viewportWidth - 8;
      var topEdge = viewportTop + 8;
      var bottomEdge = viewportTop + viewportHeight - 8;
      var adminbar = document.getElementById('wpadminbar');
      if (adminbar) {
        var bar = adminbar.getBoundingClientRect();
        if (bar.top <= topEdge && bar.bottom > topEdge) topEdge = Math.min(bottomEdge, bar.bottom + 8);
      }
      var width = Math.max(0, rightEdge - leftEdge);
      var height = Math.max(0, bottomEdge - topEdge);
      dropdown.style.left = '0px';
      dropdown.style.right = 'auto';
      dropdown.style.top = '0px';
      dropdown.style.bottom = 'auto';
      dropdown.style.minWidth = Math.min(260, width) + 'px';
      dropdown.style.maxWidth = width + 'px';
      dropdown.style.maxHeight = height + 'px';
      var anchor = item.getBoundingClientRect();
      var measured = dropdown.getBoundingClientRect();
      var below = Math.max(0, bottomEdge - anchor.bottom - 4);
      var above = Math.max(0, anchor.top - topEdge - 4);
      var useAbove = measured.height > below && above > below;
      var availableHeight = Math.min(height, useAbove ? above : below);
      // An anchor at a viewport edge may leave no useful adjacent space. In
      // that case the panel uses the viewport and scrolls its own destinations.
      if (availableHeight < Math.min(80, height)) availableHeight = height;
      dropdown.style.maxHeight = availableHeight + 'px';
      measured = dropdown.getBoundingClientRect();
      var x = Math.min(Math.max(anchor.left, leftEdge), Math.max(leftEdge, rightEdge - measured.width));
      var preferredY = useAbove ? anchor.top - measured.height - 4 : anchor.bottom + 4;
      var y = Math.min(Math.max(preferredY, topEdge), Math.max(topEdge, bottomEdge - measured.height));
      dropdown.style.left = x + 'px';
      dropdown.style.top = y + 'px';
      dropdown.scrollTop = previousScrollTop;
      keepSubnavFocusVisible(dropdown);
    }
    function keepSubnavFocusVisible(dropdown) {
      var control = document.activeElement;
      if (!control || !dropdown.contains(control) || dropdown.hidden) return;
      var box = control.getBoundingClientRect();
      if (!box.width || !box.height) return;
      var panel = dropdown.getBoundingClientRect();
      var top = panel.top + dropdown.clientTop;
      var bottom = top + dropdown.clientHeight;
      var delta = box.top < top ? box.top - top : (box.bottom > bottom ? box.bottom - bottom : 0);
      if (delta) dropdown.scrollTop += delta;
    }
    function positionOpenSubnavItems() {
      subnavPositionPending = false;
      subnavItems.forEach(function (item) { if (item.classList.contains('is-open')) positionSubnavItem(item); });
    }
    function scheduleSubnavPosition() {
      if (subnavPositionPending) return;
      subnavPositionPending = true;
      if (window.requestAnimationFrame) window.requestAnimationFrame(positionOpenSubnavItems);
      else window.setTimeout(positionOpenSubnavItems, 0);
    }
    function closeSubnavItem(item, returnFocus) {
      if (!item) return;
      item.classList.remove('is-open');
      subnavOpenModes.delete(item);
      var dropdown = item.querySelector('[data-marr-subnav-dropdown]');
      var restoreVisibleFocus = returnFocus || (dropdown && dropdown.contains(document.activeElement));
      if (dropdown) { dropdown.hidden = true; setSubnavFocusable(dropdown, false); }
      var toggle = item.querySelector('[data-marr-subnav-toggle]');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'false');
        if (restoreVisibleFocus) toggle.focus();
      }
    }
    function closeOtherSubnavItems(current) {
      subnavItems.forEach(function (item) { if (item !== current) closeSubnavItem(item, false); });
    }
    subnavItems.forEach(function (item) {
      var toggle = item.querySelector('[data-marr-subnav-toggle]');
      var dropdown = item.querySelector('[data-marr-subnav-dropdown]');
      if (!toggle || !dropdown) return;
      dropdown.hidden = !item.classList.contains('is-open');
      setSubnavFocusable(dropdown, !dropdown.hidden);
      if (!dropdown.hidden) subnavOpenModes.set(item, 'explicit');
      function openItem(mode) {
        closeOtherSubnavItems(item);
        item.classList.add('is-open');
        if (mode !== 'hover' || subnavOpenModes.get(item) !== 'explicit') subnavOpenModes.set(item, mode === 'hover' ? 'hover' : 'explicit');
        dropdown.hidden = false;
        setSubnavFocusable(dropdown, true);
        toggle.setAttribute('aria-expanded', 'true');
        positionSubnavItem(item);
      }
      function destinations() {
        return Array.prototype.slice.call(dropdown.querySelectorAll('a[href], button:not([disabled])')).filter(function (control) { return control.getAttribute('tabindex') !== '-1'; });
      }
      function focusDestination(control) {
        if (!control) return;
        control.focus({preventScroll: true});
        if (control.scrollIntoView) control.scrollIntoView({block: 'nearest', inline: 'nearest'});
      }
      toggle.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (item.classList.contains('is-open') && subnavOpenModes.get(item) === 'explicit') closeSubnavItem(item, false); else openItem('explicit');
      });
      toggle.addEventListener('keydown', function (event) {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        event.preventDefault();
        openItem();
        var controls = destinations();
        focusDestination(controls[event.key === 'ArrowUp' ? controls.length - 1 : 0]);
      });
      item.addEventListener('mouseenter', function () { openItem('hover'); });
      item.addEventListener('mouseleave', function () {
        if (!item.contains(document.activeElement)) closeSubnavItem(item, false);
      });
      item.addEventListener('focusout', function () {
        window.setTimeout(function () {
          if (!item.contains(document.activeElement)) closeSubnavItem(item, false);
        }, 0);
      });
      dropdown.addEventListener('click', function (event) {
        if (event.target && event.target.closest && event.target.closest('a')) closeSubnavItem(item, false);
      });
      dropdown.addEventListener('focusin', function () { keepSubnavFocusVisible(dropdown); });
      dropdown.addEventListener('keydown', function (event) {
        var controls = destinations();
        var index = controls.indexOf(document.activeElement);
        var next = index;
        if (event.key === 'ArrowDown') next = (index + 1) % controls.length;
        else if (event.key === 'ArrowUp') next = (index + controls.length - 1) % controls.length;
        else if (event.key === 'Home') next = 0;
        else if (event.key === 'End') next = controls.length - 1;
        else return;
        if (!controls.length) return;
        event.preventDefault();
        focusDestination(controls[next]);
      });
    });
    document.addEventListener('click', function (event) {
      subnavItems.forEach(function (item) { if (!item.contains(event.target)) closeSubnavItem(item, false); });
    });
    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') return;
      var openItem = subnavItems.find(function (item) { return item.classList.contains('is-open'); });
      if (openItem) { event.preventDefault(); closeSubnavItem(openItem, true); }
    });
    window.addEventListener('resize', scheduleSubnavPosition);
    window.addEventListener('scroll', function (event) {
      // Scrolling inside the fixed menu moves its destinations, not its
      // anchor. Repositioning here would fight the browser's Tab scrolling.
      if (event.target && event.target.closest && event.target.closest('[data-marr-subnav-dropdown]')) return;
      scheduleSubnavPosition();
    }, true);
    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', scheduleSubnavPosition);
      window.visualViewport.addEventListener('scroll', scheduleSubnavPosition);
    }
  }

// Install before unlocking only server-marked, otherwise eligible buttons.
// Ordinary forms and controls disabled for permissions or licensing stay untouched.
(function () {
  if (document.aedConfirmGuardInstalled) { return; }
  function failureDescription(form, button, visible) {
    var references = (button.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    if (!Array.isArray(button.aedConfirmGuidanceIds)) {
      button.aedConfirmGuidanceIds = [];
      form.querySelectorAll('[data-marr-confirm-guidance]').forEach(function (node) {
        if (node.id && references.indexOf(node.id) !== -1) { button.aedConfirmGuidanceIds.push(node.id); }
      });
    }
    var owned = button.aedConfirmGuidanceIds;
    references = visible ? references.concat(owned) : references.filter(function (id) { return owned.indexOf(id) === -1; });
    references = references.filter(function (id, index) { return references.indexOf(id) === index; });
    if (references.length) { button.setAttribute('aria-describedby', references.join(' ')); }
    else { button.removeAttribute('aria-describedby'); }
  }
  function revealFailure(form) {
    form.querySelectorAll('[data-marr-confirm-guidance]').forEach(function (node) { node.hidden = false; });
    form.querySelectorAll('button[data-marr-confirm-pending="1"]').forEach(function (button) {
      if (button.form === form) { failureDescription(form, button, true); button.disabled = true; }
    });
  }
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches('form[data-marr-confirm]') || !form.closest('.marr-wrap')) { return; }
    var accepted = false;
    var message = form.getAttribute('data-marr-confirm') || '';
    try {
      accepted = message.trim() !== '' && typeof window.confirm === 'function' && window.confirm(message);
    } catch (error) { revealFailure(form); }
    if (!accepted) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (message.trim() === '' || typeof window.confirm !== 'function') { revealFailure(form); }
    }
  }, true);
  document.aedConfirmGuardInstalled = true;
  function enableConfirmedActions() {
    if (typeof window.confirm !== 'function') { return; }
    document.querySelectorAll('.marr-wrap form[data-marr-confirm]').forEach(function (form) {
      if ((form.getAttribute('data-marr-confirm') || '').trim() === '') { return; }
      form.querySelectorAll('button[data-marr-confirm-pending="1"]').forEach(function (button) {
        if (button.form === form) { failureDescription(form, button, false); button.disabled = false; }
      });
      form.querySelectorAll('[data-marr-confirm-guidance]').forEach(function (node) { node.hidden = true; });
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', enableConfirmedActions, { once: true });
  } else { enableConfirmedActions(); }
})();

// Presentation previews use the server formatter. Unsaved controls stay in the
// current form; neither preview nor reset invokes the settings-save action.
(function () {
  function setupPresentationControls() {
    document.querySelectorAll('[data-marr-presentation]').forEach(function (panel, panelIndex) {
      if (panel.getAttribute('data-marr-presentation-ready') === '1') return;
      panel.setAttribute('data-marr-presentation-ready', '1');
      var edit = panel.querySelector('[data-marr-presentation-edit]');
      if (!edit) return;
      var mode = panel.querySelector('[data-marr-presentation-mode]');
      var status = panel.querySelector('[data-marr-presentation-status]');
      var output = panel.querySelector('[data-marr-presentation-preview-output]');
      var previewButton = panel.querySelector('[data-marr-presentation-preview]');
      var resetButton = panel.querySelector('[data-marr-presentation-reset]');
      var revision = 0;
      var busy = false;
      var pendingDefault = false;
      var iconUrls = Object.create(null);
      var iconPreview = panel.querySelector('[data-marr-presentation-icon-preview]');
      var iconLabel = panel.querySelector('[data-marr-presentation-icon-label]');
      var fields = Array.prototype.slice.call(edit.querySelectorAll('[data-marr-presentation-field]'));
      function message(key) { return panel.getAttribute('data-marr-' + key) || ''; }
      function field(path) { return fields.find(function (item) { return item.getAttribute('data-marr-presentation-field') === path; }); }
      function readFields() {
        var values = Object.create(null);
        fields.forEach(function (item) {
          values[item.getAttribute('data-marr-presentation-field')] = item.type === 'checkbox' ? item.checked : item.value;
        });
        return values;
      }
      function pathValue(rules, path) {
        var parts = path.split('.');
        var value = rules;
        for (var at = 0; at < parts.length; at += 1) {
          if (!value || typeof value !== 'object' || !Object.prototype.hasOwnProperty.call(value, parts[at])) return undefined;
          value = value[parts[at]];
        }
        return value;
      }
      function updateParagraphPreset() {
        var preset = panel.querySelector('[data-marr-presentation-paragraph-preset]');
        var target = field('paragraph_target_chars');
        if (preset && target) preset.value = ['0', '80', '160', '280'].indexOf(String(target.value)) !== -1 ? String(target.value) : 'custom';
      }
      function showIcon() {
        var input = field('balloons.icon_media_id');
        var id = input && /^\d+$/.test(String(input.value)) ? Number(input.value) : 0;
        if (iconLabel) iconLabel.textContent = message(id > 0 ? 'media-selected' : 'media-empty');
        if (iconPreview) {
          var url = id > 0 ? iconUrls[id] : '';
          if (url) iconPreview.setAttribute('src', url); else iconPreview.removeAttribute('src');
          iconPreview.hidden = !url;
        }
      }
      function applyRules(rules) {
        if (!rules || typeof rules !== 'object' || Array.isArray(rules)) throw new Error('presentation_rules_shape');
        fields.forEach(function (item) {
          var value = pathValue(rules, item.getAttribute('data-marr-presentation-field'));
          if (value === undefined) {
            var stylePath = item.getAttribute('data-marr-presentation-field');
            if (stylePath === 'style_inheritance.faq' || stylePath === 'style_inheritance.list_boxes') value = 'inherit';
            else if (stylePath === 'style_inheritance.sample_post_id') value = 0;
            else return;
          }
          if (item.type === 'checkbox') item.checked = value === true || value === 1 || value === '1';
          else if (typeof value === 'string' || typeof value === 'number') item.value = String(value);
        });
        updateParagraphPreset();
        showIcon();
      }
      function applyFlat(values) {
        fields.forEach(function (item) {
          var path = item.getAttribute('data-marr-presentation-field');
          if (!Object.prototype.hasOwnProperty.call(values, path)) return;
          if (item.type === 'checkbox') item.checked = values[path] === true;
          else item.value = String(values[path]);
        });
        updateParagraphPreset();
        showIcon();
      }
      var initialRules = readFields();
      var customRules = initialRules;
      function signature() { return JSON.stringify(readFields()) + '\n' + (mode ? mode.value : 'global'); }
      var savedSignature = signature();
      // Include the media ID, which is intentionally hidden from the ordinary
      // input snapshot, in the existing page-reload safety registry.
      if (window.AEDFWPageReloadSafety && typeof window.AEDFWPageReloadSafety.register === 'function') {
        window.AEDFWPageReloadSafety.register('article-presentation-' + panelIndex, function () { return signature() === savedSignature; });
      }
      var owningForm = panel.closest && panel.closest('form');
      if (owningForm) owningForm.addEventListener('submit', function (event) {
        Promise.resolve().then(function () { if (!event.defaultPrevented && (!owningForm.checkValidity || owningForm.checkValidity())) savedSignature = signature(); });
      });
      var originalIcon = field('balloons.icon_media_id');
      if (originalIcon && iconPreview && iconPreview.getAttribute('src')) iconUrls[originalIcon.value] = iconPreview.getAttribute('src');
      function modeState() { edit.disabled = !!mode && mode.value !== 'custom'; }
      function setBusy(value) {
        busy = value;
        if (previewButton) previewButton.disabled = value;
        if (resetButton) resetButton.disabled = value;
        panel.setAttribute('aria-busy', value ? 'true' : 'false');
      }
      function preview(defaults, applyDefaults) {
        if (busy || !window.fetch || !window.FormData) return;
        if (defaults) pendingDefault = false;
        var url = panel.getAttribute('data-marr-presentation-url');
        var nonce = panel.getAttribute('data-marr-presentation-nonce');
        if (!url || !nonce) { if (status) status.textContent = message('presentation-failed'); return; }
        var form = new FormData();
        form.append('action', 'marr_article_presentation_preview');
        form.append('_ajax_nonce', nonce);
        form.append('mode', defaults ? 'default' : 'preview');
        var values = readFields();
        if (!defaults) Object.keys(values).forEach(function (path) {
          var name = 'article_presentation[' + path.split('.').join('][') + ']';
          form.append(name, typeof values[path] === 'boolean' ? (values[path] ? '1' : '0') : String(values[path]));
        });
        var sentRevision = revision;
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var timer = controller ? window.setTimeout(function () { controller.abort(); }, 15000) : null;
        setBusy(true);
        if (status) status.textContent = message('presentation-wait');
        fetch(url, { method: 'POST', credentials: 'same-origin', body: form, signal: controller ? controller.signal : undefined })
          .then(function (response) { if (!response.ok) throw new Error('presentation_http'); return response.json(); })
          .then(function (response) {
            if (!response || response.success !== true || !response.data || typeof response.data.html !== 'string') {
              var failure = new Error('presentation_response');
              if (response && response.data && typeof response.data.message === 'string' && response.data.message.length <= 1000) failure.presentationMessage = response.data.message;
              throw failure;
            }
            if (revision !== sentRevision) { if (status) status.textContent = message('presentation-changed'); return; }
            if (applyDefaults) {
              applyRules(response.data.rules);
              if (mode) mode.value = 'default';
              customRules = readFields();
              revision += 1;
              modeState();
            }
            if (output) { output.innerHTML = response.data.html; output.hidden = false; }
            var warnings = Array.isArray(response.data.warnings) ? response.data.warnings.map(function (item) {
              var text = typeof item === 'string' ? item : (item && typeof item === 'object' && typeof item.message === 'string' ? item.message : '');
              return text.length <= 1000 ? text : '';
            }).filter(function (item) { return item !== ''; }) : [];
            if (status) status.textContent = (applyDefaults ? message('presentation-reset') : message('presentation-complete')) + (warnings.length ? ' ' + warnings.join(' ') : '');
          })
          .catch(function (error) { if (status) status.textContent = error && error.presentationMessage ? error.presentationMessage : message('presentation-failed'); })
          .finally(function () {
            if (timer !== null) window.clearTimeout(timer);
            setBusy(false);
            if (pendingDefault && mode && mode.value === 'default') preview(true, true);
          });
      }
      edit.addEventListener('input', function () { revision += 1; customRules = readFields(); updateParagraphPreset(); });
      edit.addEventListener('change', function () { revision += 1; customRules = readFields(); updateParagraphPreset(); showIcon(); });
      var preset = panel.querySelector('[data-marr-presentation-paragraph-preset]');
      if (preset) preset.addEventListener('change', function () {
        if (preset.value !== 'custom' && field('paragraph_target_chars')) field('paragraph_target_chars').value = preset.value;
        revision += 1; customRules = readFields();
      });
      if (mode) mode.addEventListener('change', function () {
        revision += 1;
        if (mode.value === 'inherit') applyFlat(initialRules);
        if (mode.value === 'custom') applyFlat(customRules);
        modeState();
        if (mode.value === 'default') { pendingDefault = true; preview(true, true); }
      });
      if (previewButton) previewButton.addEventListener('click', function () { preview(!!mode && mode.value === 'default', !!mode && mode.value === 'default'); });
      if (resetButton) resetButton.addEventListener('click', function () { preview(true, true); });
      var choose = panel.querySelector('[data-marr-presentation-media]');
      if (choose) choose.addEventListener('click', function () {
        if (!window.wp || typeof window.wp.media !== 'function') { if (status) status.textContent = message('media-unavailable'); return; }
        var frame = window.wp.media({ title: message('media-title'), button: { text: message('media-button') }, library: { type: 'image' }, multiple: false });
        frame.on('select', function () {
          var selection = frame.state().get('selection').first();
          var image = selection && selection.toJSON();
          if (!image || !Number.isInteger(Number(image.id)) || Number(image.id) < 1) return;
          var imageUrl = image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url;
          try { var parsed = new URL(imageUrl, window.location.href); if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') return; imageUrl = parsed.href; } catch (error) { return; }
          field('balloons.icon_media_id').value = String(image.id);
          iconUrls[image.id] = imageUrl;
          revision += 1; customRules = readFields(); showIcon();
        });
        frame.open();
      });
      var clear = panel.querySelector('[data-marr-presentation-media-clear]');
      if (clear) clear.addEventListener('click', function () { field('balloons.icon_media_id').value = '0'; revision += 1; customRules = readFields(); showIcon(); });
      updateParagraphPreset();
      modeState();
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setupPresentationControls, { once: true });
  else setupPresentationControls();
})();
