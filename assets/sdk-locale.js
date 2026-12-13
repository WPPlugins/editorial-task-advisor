(function () {
  'use strict';
  var config = window.AEDFWSdkLocale;
  if (!config || config.moduleId !== '37250' || !/^(ja|en_US)$/.test(config.uiLocale) || !config.localePreferenceEpoch || !config.localeStateKey || config.localeStateKey.indexOf('aedfw:locale:') !== 0) return;
  var snapshot = {uiLocale:config.uiLocale, localePreferenceEpoch:config.localePreferenceEpoch, localeStateKey:config.localeStateKey};
  var reloading = false, invalidated = false, staleRender = false, revalidation = null, revalidationFailed = false, revision = 0, lastSignal = '';
  // Reload safety is page-wide and deliberately broader than translation or
  // action ownership. Keep values/File objects only in this document's memory.
  var inputValues = new WeakMap(), touchedFields = new Set();
  function ownedModals() { return Array.prototype.slice.call(document.querySelectorAll('.fs-modal[data-aedfw-sdk-module="37250"]')); }
  function ownModal(node) { return node && node.closest && node.closest('.fs-modal[data-aedfw-sdk-module="37250"]'); }
  function ownedFields() { var fields=[]; ownedModals().forEach(function(modal){fields=fields.concat(Array.prototype.slice.call(modal.querySelectorAll('input,textarea,select')));}); return fields.filter(function(field){return !/^(hidden|submit|button|reset)$/i.test(field.type||'');}); }
  function safetyField(field) { return field&&field.matches&&((field.matches('input,textarea,select')&&!/^(hidden|submit|button|reset)$/i.test(field.type||''))||(field.hasAttribute('contenteditable')&&(field.getAttribute('contenteditable')||'').toLowerCase()!=='false'&&!field.matches('input,textarea,select'))); }
  function safetyFields() { return Array.prototype.slice.call(document.querySelectorAll('input,textarea,select,[contenteditable]')).filter(safetyField); }
  function fieldValue(field) {
    if (field.type === 'file') return Array.prototype.slice.call(field.files||[]);
    if (field.type === 'checkbox' || field.type === 'radio') return field.checked;
    if (field.multiple && field.options) return Array.prototype.filter.call(field.options,function(option){return option.selected;}).map(function(option){return option.value;}).join('\u0000');
    return !field.matches('input,textarea,select')&&field.hasAttribute('contenteditable') ? field.textContent : field.value;
  }
  function snapshotNewFields() { safetyFields().forEach(function(field){if(!inputValues.has(field)){inputValues.set(field,fieldValue(field));if(field.type==='file'&&field.files&&field.files.length>0)touchedFields.add(field);}}); }
  function fieldDirty(field) { var current=fieldValue(field),previous=inputValues.get(field);return touchedFields.has(field)||!inputValues.has(field)||(field.type==='file'?previous.length!==current.length||previous.some(function(file,index){return file!==current[index];}):previous!==current); }
  function dirty(excludedField) { return Array.from(touchedFields).some(function(field){return field!==excludedField;})||safetyFields().some(function(field){return field!==excludedField&&((field.type==='file'&&field.files&&field.files.length>0)||fieldDirty(field));}); }
  function framePending() { return !!document.querySelector('iframe'); }
  var reloadSafety=window.AEDFWPageReloadSafety;
  if(!reloadSafety||typeof reloadSafety.register!=='function'||typeof reloadSafety.canReload!=='function'){
    var guards=Object.create(null);
    reloadSafety={register:function(name,guard){guards[name]=guard;},canReload:function(excludedField){return Object.keys(guards).every(function(name){try{return guards[name](excludedField)===true;}catch(ignored){return false;}});}};
    window.AEDFWPageReloadSafety=reloadSafety;
  }
  reloadSafety.register('sdk',function(excludedField){return !dirty(excludedField)&&!framePending();});
  ['input','change'].forEach(function(type){document.addEventListener(type,function(event){var field=event.target;if(safetyField(field))touchedFields.add(field);},true);});
  // Only a validated, uncancelled own product form submission releases its
  // submitted controls. A blocked language submit preserves every other value.
  document.addEventListener('submit',function(event){var form=event.target;if(!form||!form.closest||!form.closest('.marr-wrap'))return;Promise.resolve().then(function(){if(!event.defaultPrevented&&(!form.checkValidity||form.checkValidity()))safetyFields().forEach(function(field){if(field.form===form||field.closest('form')===form){inputValues.set(field,fieldValue(field));touchedFields.delete(field);}});});});
  function reloadFresh(explicit) { if(!explicit&&!reloadSafety.canReload()){notice(false,false,framePending());return;}if(!reloading){reloading=true;window.location.reload();} }
  function message(key) { var value=config.messages&&config.messages[key]; if(typeof value!=='string') throw new Error('AED_SDK_LOCALE_MESSAGE_MISSING:'+key); return value; }
  function positionNotice(node) {
    // An existing dialog can become active without adding a child node. Keep
    // the retained-input guidance inside the visible owned dialog in that case.
    var active=document.querySelector('.fs-modal.active[data-aedfw-sdk-module="37250"] .fs-modal-dialog'),parent=active||document.querySelector('#wpbody-content')||document.body;
    if(node.parentNode!==parent)parent.insertBefore(node,parent.firstChild);
  }
  function notice(failed, checking, frame) {
    var node=document.querySelector('[data-aedfw-sdk-locale-refresh]');
    if(!node){node=document.createElement('div');node.className='notice notice-warning inline';node.setAttribute('data-aedfw-sdk-locale-refresh','');node.setAttribute('role','status');node.setAttribute('aria-live','polite');
      node.appendChild(document.createElement('p'));var button=document.createElement('button');button.type='button';button.className='button';button.textContent=message('localeReload');button.addEventListener('click',function(){reloadFresh(true);});node.appendChild(button);
    }
    node.setAttribute('lang',snapshot.uiLocale==='ja'?'ja':'en');
    // Closing a retained dialog must not leave its only notice hidden inside it.
    positionNotice(node);
    var text=message(checking?'localeChecking':((failed||revalidationFailed)?'localeRecheckFailed':(frame?'localeFramePending':'localeChangedUnsaved')));
    if(node.querySelector('p').textContent!==text)node.querySelector('p').textContent=text;
  }
  function blockPaint() { ownedModals().forEach(function(modal){modal.setAttribute('data-aedfw-sdk-render-blocked','');}); }
  function publish(state) { try { localStorage.setItem(state.localeStateKey,JSON.stringify({locale:state.uiLocale,epoch:state.localePreferenceEpoch})); } catch(ignored){} }
  function revalidate() {
    if(revalidation)return revalidation;
    revalidationFailed=false;
    var requestRevision=revision;
    var body=new URLSearchParams();body.set('action',config.localeStateAction);body.set('_ajax_nonce',config.localeStateNonce);
    revalidation=fetch(config.localeStateUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString()})
      .then(function(response){if(!response||response.ok!==true)throw new Error('AED_SDK_LOCALE_HTTP_FAILURE');return response.json();}).then(function(payload){
        var state=payload&&payload.success===true&&payload.data;
        if(!state||typeof state.uiLocale!=='string'||! /^(ja|en_US)$/.test(state.uiLocale)||typeof state.localePreferenceEpoch!=='string'||!state.localePreferenceEpoch||state.localeStateKey!==snapshot.localeStateKey)throw new Error('AED_SDK_LOCALE_STATE_INVALID');
        // A later cross-tab signal supersedes this in-flight captured response.
        if(requestRevision!==revision)return false;
        publish(state);
        if(state.uiLocale===snapshot.uiLocale&&state.localePreferenceEpoch===snapshot.localePreferenceEpoch&&!staleRender){invalidated=false;ownedModals().forEach(function(modal){modal.removeAttribute('data-aedfw-sdk-render-blocked');});var previous=document.querySelector('[data-aedfw-sdk-locale-refresh]');if(previous)previous.remove();return true;}
        invalidated=true;blockPaint();if(dirty()||framePending())notice(false,false,framePending());else reloadFresh();return false;
      }).catch(function(){if(requestRevision===revision){revalidationFailed=true;invalidated=true;blockPaint();notice(true);}return false;}).finally(function(){revalidation=null;if(requestRevision!==revision)revalidate();});
    return revalidation;
  }
  function signal(value) { return value&&(value.locale==='ja'||value.locale==='en_US')&&typeof value.epoch==='string'&&value.epoch; }
  function changed(value) { return signal(value)&&(value.locale!==snapshot.uiLocale||value.epoch!==snapshot.localePreferenceEpoch); }
  function checkFresh(value, forceBlock) {
    if(value){var key=value.locale+'\u0000'+value.epoch;if(key===lastSignal&&revalidation)return revalidation;lastSignal=key;}
    revision++;
    // Focus and visibility are requests to verify freshness, not evidence that
    // the locale changed. Cancelling a click during an ordinary same-state
    // background check made native SDK actions require a second click.
    // A changed signal (including same-locale ABA), stale template, or previous
    // failed check still blocks synchronously until an authoritative reply.
    if(forceBlock||changed(value)||staleRender||invalidated){invalidated=true;blockPaint();notice(false,true,framePending());}
    return revalidate();
  }
  function renderOwnedSnooze(modal) {
    // The pinned template has two complete instruction slots and a select of
    // typed duration codes. Preserve all input/option values and listeners.
    var label=modal.querySelector('.feedback-from-snooze-label'),rows=config.snooze;
    if(!label||!rows)return;
    var spans=label.querySelectorAll(':scope > span');
    if(spans[0]&&spans[0].textContent!==rows.during)spans[0].textContent=rows.during;
    if(spans[1]&&spans[1].firstChild&&spans[1].firstChild.nodeType===Node.TEXT_NODE)spans[1].firstChild.nodeValue=rows.for+' ';
    label.querySelectorAll('option').forEach(function(option){if(Object.prototype.hasOwnProperty.call(rows.options||{},option.value)&&option.textContent!==rows.options[option.value])option.textContent=rows.options[option.value];});
  }
  function renderOwnedForms(modal) {
    var rows=config.formPresentation;if(!rows)return;
    var kind=modal.getAttribute('data-aedfw-sdk-form');
    if(kind==='update_email_address'){
      var prompt=modal.querySelector('.fs-modal-panel > p'),both=modal.querySelector('.fs-email-addresses-ownership-options input[value="both"]');
      if(prompt&&prompt.textContent!==rows.emailPrompt)prompt.textContent=rows.emailPrompt;
      var label=both&&both.closest('label'),labelText=label&&label.querySelector(':scope > span:last-child');
      if(labelText&&labelText.textContent!==rows.emailBoth)labelText.textContent=rows.emailBoth;
      modal.querySelectorAll('.fs-email-addresses-ownership-options > p > strong:not(.fs-new-email-address),.fs-assets-transfership-options > p > strong:not(.fs-new-email-address),.fs-assets-transfership-options label span strong:not(.fs-new-email-address)').forEach(function(value){value.setAttribute('data-aedfw-sdk-user-value','account-email');});
      modal.querySelectorAll('.fs-new-email-address').forEach(function(value){value.setAttribute('data-aedfw-sdk-user-value','entered-email');});
    }
    if(kind==='resend_license_key'){
      var close=modal.querySelector('.fs-close[title]');if(close&&close.getAttribute('title')!==rows.dismiss)close.setAttribute('title',rows.dismiss);
      modal.querySelectorAll('input[type="radio"][name="email-address"]').forEach(function(input){var label=input.closest('label');if(input.value==='other'||!label||label.querySelector('[data-aedfw-sdk-user-value]'))return;Array.prototype.slice.call(label.childNodes).forEach(function(node){if(node.nodeType===Node.TEXT_NODE&&node.textContent.trim()===input.value){var value=document.createElement('span');value.setAttribute('data-aedfw-sdk-user-value','account-email');label.insertBefore(value,node);value.appendChild(node);}});});
    }
    if(kind==='start_trial'){
      var button=modal.querySelector('.button-connect');if(button&&button.textContent!==rows.trialApprove)button.textContent=rows.trialApprove;
      var paragraph=modal.querySelector('.fs-modal-body > p'),service=paragraph&&paragraph.querySelector('a[href="https://freemius.com"]');
      if(paragraph&&service&&service.textContent==='freemius.com'){
        var parts=rows.trialDisclosure.split('%service%'),expected=parts.join(service.textContent);
        if(parts.length===2&&paragraph.textContent!==expected){paragraph.replaceChildren(document.createTextNode(parts[0]),service,document.createTextNode(parts[1]));}
        service.setAttribute('data-aedfw-sdk-service-token','freemius.com');
      }
    }
    // An actual user-change option associates an owner ID with a saved email.
    // Mark only that value node; adjacent prompt/Other labels remain UI-owned.
    if(modal.matches('.fs-modal-change-user-ai-editorial-desk-for-wp'))modal.querySelectorAll('input[name="fs_email_address"]').forEach(function(input){
      if(!/^\d+$/.test(input.value))return;
      var label=modal.querySelector('label[for="'+input.id+'"]');if(label)label.setAttribute('data-aedfw-sdk-user-value','license-owner-email');
    });
    if(modal.matches('.fs-modal-opt-out[data-plugin-id="37250"]'))modal.querySelectorAll('.fs-close [title]').forEach(function(close){if(close.title!==rows.dismiss)close.title=rows.dismiss;});
  }
  function annotateOwnedModals() {
    // Direct identifiers and product output metadata, never generic class/page
    // inference, prove the modal owner. The generic email/resend forms receive
    // metadata at their own exact emitted-script boundary in PHP.
    document.querySelectorAll('.fs-modal-subscription-cancellation-37250,.fs-modal-license-activation-ai-editorial-desk-for-wp,.fs-modal-change-user-ai-editorial-desk-for-wp,.fs-modal-developer-license-debug-mode-ai-editorial-desk-for-wp,.fs-modal-opt-out[data-plugin-id="37250"],.fs-modal[data-aedfw-sdk-module="37250"]').forEach(function(modal){
      var locale=modal.getAttribute('data-aedfw-sdk-ui-locale'),epoch=modal.getAttribute('data-aedfw-sdk-ui-epoch');
      if((locale&&locale!==snapshot.uiLocale)||(epoch&&epoch!==snapshot.localePreferenceEpoch))staleRender=true;
      modal.setAttribute('data-aedfw-sdk-module','37250');
      if(!locale)modal.setAttribute('data-aedfw-sdk-ui-locale',snapshot.uiLocale);
      if(!epoch)modal.setAttribute('data-aedfw-sdk-ui-epoch',snapshot.localePreferenceEpoch);
      modal.setAttribute('lang',(locale||snapshot.uiLocale)==='ja'?'ja':'en');
    });
    document.querySelectorAll('.fs-modal-deactivation-feedback [data-aedfw-sdk-module="37250"]').forEach(function(marker){
      var modal=marker.closest('.fs-modal-deactivation-feedback');if(!modal)return;
      if(marker.getAttribute('data-aedfw-sdk-ui-locale')!==snapshot.uiLocale||marker.getAttribute('data-aedfw-sdk-ui-epoch')!==snapshot.localePreferenceEpoch)staleRender=true;
      modal.setAttribute('data-aedfw-sdk-module','37250');modal.setAttribute('data-aedfw-sdk-ui-locale',marker.getAttribute('data-aedfw-sdk-ui-locale'));modal.setAttribute('data-aedfw-sdk-ui-epoch',marker.getAttribute('data-aedfw-sdk-ui-epoch'));modal.setAttribute('lang',marker.getAttribute('data-aedfw-sdk-ui-locale')==='ja'?'ja':'en');
    });
    snapshotNewFields();
    if(!invalidated&&!staleRender)ownedModals().forEach(renderOwnedSnooze);
    if(!invalidated&&!staleRender)ownedModals().forEach(renderOwnedForms);
    if(invalidated||staleRender){blockPaint();var previousNotice=document.querySelector('[data-aedfw-sdk-locale-refresh]');if(previousNotice)positionNotice(previousNotice);if(staleRender&&!invalidated)checkFresh();}
  }
  // Owned SDK templates append outside the page buffer; explicit module/epoch
  // markers establish ownership. Never translate DOM text or user response data.
  var observer=new MutationObserver(annotateOwnedModals);
  function start(){annotateOwnedModals();observer.observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['class']});var prior;try{prior=JSON.parse(localStorage.getItem(snapshot.localeStateKey)||'null');}catch(ignored){}if(changed(prior))checkFresh(prior);else checkFresh(null,true);}
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start,{once:true});else start();
  window.addEventListener('storage',function(event){if(event.key!==snapshot.localeStateKey||!event.newValue)return;var value;try{value=JSON.parse(event.newValue);}catch(ignored){return;}if(changed(value))checkFresh(value);});
  window.addEventListener('aedfw:locale-changed',function(event){if(changed(event.detail))checkFresh(event.detail);});
  window.addEventListener('focus',function(){checkFresh();});
  document.addEventListener('visibilitychange',function(){if(document.visibilityState==='visible')checkFresh();});
  // A restored document may have missed its storage signal while suspended.
  // Its captured UI must stay blocked until the server confirms the revision.
  window.addEventListener('pageshow',function(event){if(event.persisted)checkFresh(null,true).then(function(current){if(current){if(reloadSafety.canReload())reloadFresh();else notice(false,false,framePending());}});});
  function ownAccountForm(node) { var form=node&&node.closest&&node.closest('form');return form&&form.querySelector('input[type="hidden"][name="fs_email_ai-editorial-desk-for-wp"]'); }
  function ownLauncher(node) {
    var link=node&&node.closest&&node.closest('a,button,input[type="submit"],input[type="checkbox"]');if(!link)return null;
    if(link.matches('#the-list .deactivate > a')){var marker=link.nextElementSibling;if(marker&&marker.matches('.fs-module-id[data-module-id="37250"]'))return '.fs-modal-deactivation-feedback[data-aedfw-sdk-module="37250"]';}
    if(link.matches('span.activate-license.ai-editorial-desk-for-wp a,.activate-license-trigger.ai-editorial-desk-for-wp'))return '.fs-modal-license-activation-ai-editorial-desk-for-wp';
    if(link.matches('a.show-license-resend-modal-ai-editorial-desk-for-wp'))return '.fs-modal[data-aedfw-sdk-form="resend_license_key"]';
    if(link.matches('span.opt-in-or-opt-out.ai-editorial-desk-for-wp a'))return '.fs-modal-opt-out[data-plugin-id="37250"]';
    if(link.matches('#fs_account_details .button-edit-email-address')&&ownAccountForm(link))return '.fs-modal[data-aedfw-sdk-form="update_email_address"]';
    if(link.matches('input[type="checkbox"][id*="select-all"]')){var table=link.closest('table'),expired=table&&table.querySelectorAll('tbody input[type="checkbox"].license-expired:not([disabled])');if(expired&&expired.length===1&&expired[0].matches('[data-aedfw-sdk-module="37250"][data-aedfw-sdk-launcher="premium-upgrade"]'))return '[data-aedfw-sdk-form="premium_upgrade"]';}
    if(link.matches('[data-aedfw-sdk-module="37250"][data-aedfw-sdk-launcher="premium-upgrade"]'))return '[data-aedfw-sdk-form="premium_upgrade"]';
    if(link.closest('[data-aedfw-sdk-account="37250"]')){if(link.matches('#fs_change_user[data-aedfw-sdk-launcher="change-user"]'))return '.fs-modal-change-user-ai-editorial-desk-for-wp';if(link.matches('.debug-license-trigger[data-aedfw-sdk-launcher="debug"]'))return '.fs-modal-developer-license-debug-mode-ai-editorial-desk-for-wp';}
    return false;
  }
  function retainDialog(selector) {
    var preferred=document.querySelector(selector),fields=ownedFields();
    function hasDirty(item){return item&&fields.some(function(field){return item.contains(field)&&fieldDirty(field);});}
    var modal=hasDirty(preferred)?preferred:ownedModals().find(hasDirty);
    if(modal){ownedModals().forEach(function(item){if(item!==modal)item.classList.remove('active');});modal.classList.add('active');document.body.classList.add('has-fs-modal');}
    notice(false,!!revalidation,framePending());
    if(modal){var reload=modal.querySelector('[data-aedfw-sdk-locale-refresh] button');if(reload)reload.focus();}
  }
  // Pending server revision blocks stale SDK actions/redraw; typed feedback
  // remains in memory and can be copied before an explicit reload decision.
  ['click','change','input','keyup'].forEach(function(type){document.addEventListener(type,function(event){
    if(!invalidated)return;
    // SDK showModal/resetModal can delete the response on Close -> reopen.
    // Intercept only a proven product launcher; restore the existing DOM rather
    // than asking the SDK to create/reset it. Native/foreign launchers continue.
    var launcher=type==='click'&&ownLauncher(event.target);
    if(launcher){event.preventDefault();event.stopImmediatePropagation();retainDialog(launcher);return;}
    if(!ownModal(event.target))return;
    if(event.target.closest('[data-aedfw-sdk-locale-refresh]'))return;
    if(type==='click'&&event.target.closest('.button-close,.fs-close')){Promise.resolve().then(function(){notice(false,!!revalidation,framePending());});return;}
    if(type==='click'&&event.target.closest('a,button,input[type="radio"],input[type="checkbox"],select'))event.preventDefault();
    event.stopImmediatePropagation();if(type==='click')notice(false,!!revalidation);
  },true);});
}());
