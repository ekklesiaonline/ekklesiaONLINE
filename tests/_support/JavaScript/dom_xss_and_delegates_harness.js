'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const rootPath = process.argv[2];
if (!rootPath) {
    throw new Error('Expected repository root path as argv[2].');
}

function makeClassList() {
    const set = new Set();
    return {
        add(...cls) { cls.forEach((c) => set.add(c)); },
        remove(...cls) { cls.forEach((c) => set.delete(c)); },
        toggle(c, force) {
            if (force === true) { set.add(c); return true; }
            if (force === false) { set.delete(c); return false; }
            if (set.has(c)) { set.delete(c); return false; }
            set.add(c);
            return true;
        },
        contains(c) { return set.has(c); },
    };
}

function makeElement(tagName, attrs = {}, id = '') {
    const attributes = { ...attrs };
    const dataset = {};
    for (const [k, v] of Object.entries(attributes)) {
        if (k.startsWith('data-')) {
            const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
            dataset[camel] = String(v);
        }
    }

    let innerHtmlValue = '';
    let textContentValue = '';
    const innerHtmlWrites = [];
    const listeners = {};
    const children = [];

    const el = {
        tagName: tagName.toUpperCase(),
        id,
        type: attributes.type || '',
        value: attributes.value || '',
        checked: Boolean(attributes.checked),
        complete: Boolean(attributes.complete),
        naturalWidth: Number(attributes.naturalWidth ?? 0),
        disabled: false,
        style: {
            _props: {},
            setProperty(name, value, priority) {
                this._props[name] = priority ? `${value} !${priority}` : String(value);
            },
        },
        dataset,
        classList: makeClassList(),
        children,
        nextElementSibling: null,
        form: null,
        srcdoc: '',
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(attributes, name) ? String(attributes[name]) : null;
        },
        setAttribute(name, val) {
            attributes[name] = String(val);
        },
        removeAttribute(name) {
            delete attributes[name];
        },
        hasAttribute(name) {
            return Object.prototype.hasOwnProperty.call(attributes, name);
        },
        addEventListener(evt, fn) {
            listeners[evt] = listeners[evt] || [];
            listeners[evt].push(fn);
        },
        dispatchEvent(eventObj) {
            eventObj.target = eventObj.target || el;
            for (const fn of listeners[eventObj.type] || []) {
                fn.call(el, eventObj);
            }
        },
        appendChild(child) {
            children.push(child);
            return child;
        },
        replaceChildren(...nodes) {
            children.length = 0;
            children.push(...nodes);
            textContentValue = nodes.map((n) => (typeof n === 'string' ? n : (n.textContent ?? ''))).join('');
        },
        contains(other) {
            return other === el || children.includes(other);
        },
        closest(selector) {
            // Supports simple attribute/tag selectors used by ui-delegates.js
            const matches = (node) => {
                if (selector === '[data-auto-submit]') return node.hasAttribute('data-auto-submit');
                if (selector === '[data-check-all-target]') return node.hasAttribute('data-check-all-target');
                if (selector === '[data-action="print"]') return node.getAttribute('data-action') === 'print';
                if (selector === 'button[type="submit"][data-confirm]:not([data-modal])') {
                    return node.tagName === 'BUTTON'
                        && node.getAttribute('type') === 'submit'
                        && node.hasAttribute('data-confirm')
                        && !node.hasAttribute('data-modal');
                }
                return false;
            };
            return matches(el) ? el : null;
        },
        get innerHTML() {
            return innerHtmlValue;
        },
        set innerHTML(val) {
            innerHtmlWrites.push(String(val));
            innerHtmlValue = String(val);
            if (val === '') {
                children.length = 0;
            }
        },
        get textContent() {
            return textContentValue;
        },
        set textContent(val) {
            textContentValue = String(val ?? '');
        },
        _innerHtmlWrites: innerHtmlWrites,
    };
    return el;
}

function makeDocument(elementsById = {}) {
    const listeners = [];
    return {
        body: makeElement('body'),
        addEventListener(type, fn, capture = false) {
            listeners.push({ type, fn, capture: Boolean(capture) });
        },
        getElementById(id) {
            return elementsById[id] || null;
        },
        querySelectorAll() {
            return [];
        },
        createElement(tag) {
            return makeElement(tag);
        },
        createTextNode(text) {
            return { nodeType: 3, textContent: String(text ?? '') };
        },
        emit(type, eventObj) {
            const event = {
                type,
                defaultPrevented: false,
                propagationStopped: false,
                preventDefault() { this.defaultPrevented = true; },
                stopImmediatePropagation() { this.propagationStopped = true; },
                ...eventObj,
            };
            for (const entry of listeners) {
                if (entry.type === type && !event.propagationStopped) {
                    entry.fn(event);
                }
            }
            return event;
        },
    };
}

function stubPhpTags(source) {
    return source
        .replace(/<\?=\s*json_encode\(([\s\S]*?)\)\s*\?>/g, '"stubbed"')
        .replace(/<\?=[\s\S]*?\?>/g, '"stubbed"');
}

// ---------------------------------------------------------------------------
// Case 1: public/assets/js/ui-delegates.js behavioral regression checks
// ---------------------------------------------------------------------------
(function testUiDelegates() {
    const src = fs.readFileSync(path.join(rootPath, 'public/assets/js/ui-delegates.js'), 'utf8');
    const doc = makeDocument();
    const confirmCalls = [];
    let confirmReturn = false;
    let printCalls = 0;

    const windowObj = {
        confirm(msg) {
            confirmCalls.push(msg);
            return confirmReturn;
        },
        print() {
            printCalls++;
        },
    };

    const ctx = vm.createContext({
        document: doc,
        window: windowObj,
    });
    vm.runInContext(src, ctx);

    // 1a. Submit button with data-confirm triggers confirm() and blocks when cancelled
    const submitBtn = makeElement('button', { type: 'submit', 'data-confirm': 'Proceed?' });
    const ev1 = doc.emit('click', { target: submitBtn });
    assert.deepStrictEqual(confirmCalls, ['Proceed?']);
    assert.strictEqual(ev1.defaultPrevented, true);

    // 1b. Modal-trigger button with data-modal MUST NOT trigger window.confirm()
    confirmCalls.length = 0;
    const revokeModalBtn = makeElement('button', {
        type: 'button',
        'data-modal': 'confirmModal',
        'data-confirm': 'Revoke?',
    });
    const ev2 = doc.emit('click', { target: revokeModalBtn });
    assert.deepStrictEqual(confirmCalls, []);
    assert.strictEqual(ev2.defaultPrevented, false);

    // 1c. Auto-submit select submits its parent form on change
    let formSubmitted = false;
    const selectEl = makeElement('select', { 'data-auto-submit': '1' });
    selectEl.form = { submit() { formSubmitted = true; } };
    doc.emit('change', { target: selectEl });
    assert.strictEqual(formSubmitted, true);

    // 1d. Broken image with data-img-fallback="next" hides img and reveals sibling
    const img = makeElement('img', { 'data-img-fallback': 'next' });
    const fallback = makeElement('div');
    fallback.classList.add('d-none');
    img.nextElementSibling = fallback;
    doc.emit('error', { target: img });
    assert.strictEqual(img.classList.contains('d-none'), true);
    assert.strictEqual(fallback.classList.contains('d-none'), false);

    // 1e. Print action triggers window.print()
    const printBtn = makeElement('button', { type: 'button', 'data-action': 'print' });
    const evPrint = doc.emit('click', { target: printBtn });
    assert.strictEqual(evPrint.defaultPrevented, true);
    assert.strictEqual(printCalls, 1);
})();

// ---------------------------------------------------------------------------
// Case 2: app/Views/attendance/manual.php DOM + textContent rendering check
// ---------------------------------------------------------------------------
(function testManualAttendanceEscaping() {
    const viewSrc = fs.readFileSync(path.join(rootPath, 'app/Views/attendance/manual.php'), 'utf8');
    const startIdx = viewSrc.indexOf('const renderRows =');
    const endIdx = viewSrc.indexOf("rowsEl.querySelectorAll('.js-attended')", startIdx);
    assert(startIdx !== -1 && endIdx !== -1, 'Unable to locate renderRows in attendance/manual.php');

    const snippet = stubPhpTags(viewSrc.slice(startIdx, endIdx)) + '\n};';
    const doc = makeDocument();
    const rowsEl = makeElement('tbody');
    const ctx = vm.createContext({ document: doc, rowsEl });
    vm.runInContext(
        `${snippet}\nrenderRows([{ id: '1"><svg/onload=1>', full_name: '<img src=x onerror=alert(1)>', email: '"<script>evil()</script>', attended: true, communicant: false }]);`,
        ctx
    );

    assert.deepStrictEqual(rowsEl._innerHtmlWrites, []);
    assert.strictEqual(rowsEl.children.length, 1);
    const tr = rowsEl.children[0];
    assert.strictEqual(tr.getAttribute('data-id'), '1"><svg/onload=1>');
    const infoTd = tr.children[0];
    assert.strictEqual(infoTd.children[0].textContent, '<img src=x onerror=alert(1)>');
    assert.strictEqual(infoTd.children[1].textContent, '"<script>evil()</script>');
})();

// ---------------------------------------------------------------------------
// Case 3: Diocese/Views/Clergy/create.php & Parish/Views/Clergy/index.php
// ---------------------------------------------------------------------------
function testClergyPersonSearch(relPath, prefix) {
    const viewSrc = fs.readFileSync(path.join(rootPath, relPath), 'utf8');
    const scriptMatch = viewSrc.match(/<script \{csp-script-nonce\}>([\s\S]*?)<\/script>/);
    assert(scriptMatch, `Missing nonced script in ${relPath}`);

    const input = makeElement('input', {}, `${prefix}person_search`);
    const hidden = makeElement('input', {}, `${prefix}person_id`);
    const results = makeElement('div', {}, `${prefix}person_results`);
    const selected = makeElement('div', {}, `${prefix}person_selected`);

    const doc = makeDocument({
        [`${prefix}person_search`]: input,
        [`${prefix}person_id`]: hidden,
        [`${prefix}person_results`]: results,
        [`${prefix}person_selected`]: selected,
    });

    const payload = {
        data: [{ id: 7, first_name: '<img src=x onerror=alert(1)>', last_name: 'Smith' }],
    };

    const ctx = vm.createContext({
        document: doc,
        encodeURIComponent,
        setTimeout(fn) { fn(); return 1; },
        clearTimeout() {},
        fetch() {
            return Promise.resolve({
                json() { return Promise.resolve(payload); },
            });
        },
    });

    vm.runInContext(stubPhpTags(scriptMatch[1]), ctx);

    input.value = 'Sm';
    input.dispatchEvent({ type: 'input' });

    return new Promise((resolve) => setImmediate(resolve)).then(() => {
        assert.strictEqual(results.children.length, 1);
        const btn = results.children[0];
        btn.dispatchEvent({ type: 'click' });

        assert.strictEqual(hidden.value, 7);
        assert.strictEqual(selected.children.length, 1);
        assert.strictEqual(selected.children[0].tagName, 'SPAN');
        assert.strictEqual(selected.children[0].textContent, '<img src=x onerror=alert(1)> Smith (#7)');
        assert.deepStrictEqual(
            selected._innerHtmlWrites.filter((w) => w !== ''),
            [],
            `${relPath} must never write non-empty innerHTML to selected`
        );
    });
}

// ---------------------------------------------------------------------------
// Case 4: Clergy/Views/FollowupWorkflow/templates.php preview srcdoc + errBox
// ---------------------------------------------------------------------------
function testFollowupTemplatePreviewAndErrors() {
    const viewSrc = fs.readFileSync(path.join(rootPath, 'Clergy/Views/FollowupWorkflow/templates.php'), 'utf8');

    // 4a. Extract error rendering block in save handler
    const errStart = viewSrc.indexOf('const list = data.errors ? Object.values(data.errors)');
    const errEnd = viewSrc.indexOf('errBox.classList.remove', errStart);
    assert(errStart !== -1 && errEnd !== -1, 'Unable to locate error-box renderer in templates.php');
    const errSnippet = stubPhpTags(viewSrc.slice(errStart, errEnd + "errBox.classList.remove('d-none');".length));

    const errBox = makeElement('div');
    const doc = makeDocument();
    const errCtx = vm.createContext({
        document: doc,
        errBox,
        data: { success: false, errors: { name: '<img src=x onerror=alert(1)>' } },
    });
    vm.runInContext(errSnippet, errCtx);
    assert.deepStrictEqual(errBox._innerHtmlWrites, []);
    assert.strictEqual(errBox.textContent, '<img src=x onerror=alert(1)>');

    // 4b. Extract preview rendering block in loadPreview()
    const prevStart = viewSrc.indexOf('// Subject\n');
    const prevEnd = viewSrc.indexOf('bodyHtmlRow?.classList.add', prevStart);
    assert(prevStart !== -1 && prevEnd !== -1, 'Unable to locate preview renderer in templates.php');
    const prevSnippet = viewSrc.slice(prevStart, prevEnd + "bodyHtmlRow?.classList.add('d-none');\n                    }".length);

    const subjectOut = makeElement('span');
    const subjectRow = makeElement('div');
    const bodyTextOut = makeElement('pre');
    const bodyHtmlOut = makeElement('iframe');
    const bodyHtmlRaw = makeElement('pre');
    const bodyHtmlRow = makeElement('div');

    const prevCtx = vm.createContext({
        subjectOut,
        subjectRow,
        bodyTextOut,
        bodyHtmlOut,
        bodyHtmlRaw,
        bodyHtmlRow,
        data: {
            success: true,
            subject: '<b>Sub</b>',
            body_text: '<b>Txt</b>',
            body_html: '<img src=x onerror=alert(1)>',
            preview_html_url: '/followup-workflow/templates/preview-html/7?visitor_id=12',
        },
    });
    vm.runInContext(prevSnippet, prevCtx);

    assert.strictEqual(subjectOut.textContent, '<b>Sub</b>');
    assert.strictEqual(bodyTextOut.textContent, '<b>Txt</b>');
    assert.strictEqual(bodyHtmlOut.getAttribute('src'), '/followup-workflow/templates/preview-html/7?visitor_id=12');
    assert.strictEqual(bodyHtmlRaw.textContent, '<img src=x onerror=alert(1)>');
    assert.deepStrictEqual(bodyHtmlOut._innerHtmlWrites, []);
}

function testDynamicStyleHydration() {
    const src = fs.readFileSync(path.join(rootPath, 'public/assets/js/ui-delegates.js'), 'utf8');
    const bar = makeElement('div', { 'data-progress-width': '42.5' });
    const clampedBar = makeElement('div', { 'data-progress-width': '150' });
    const badBar = makeElement('div', { 'data-progress-width': '50%; background:red' });
    const badge = makeElement('span', {
        'data-bg-color': '#0d6efd',
        'data-text-color': '#ffffff',
        'data-border-color': '#198754',
        'data-border-important': '1',
    });
    const ev = makeElement('a', {
        'data-css-var-event-color': '#6610f2',
        'data-css-var-agenda-color': '#dc3545',
    });
    const evil = makeElement('span', {
        'data-bg-color': 'red; background-image: url(https://evil.test)',
        'data-text-color': 'expression(alert(1))',
        'data-border-color': 'javascript:alert(1)',
        'data-css-var-event-color': '#123;color:red',
    });

    const listeners = {};
    const doc = {
        addEventListener(evt, fn) {
            listeners[evt] = fn;
        },
        querySelectorAll(selector) {
            if (selector.includes('data-progress-width')) {
                return [bar, clampedBar, badBar, badge, ev, evil];
            }
            return [];
        },
    };
    const win = {};
    const ctx = vm.createContext({ document: doc, window: win });
    vm.runInContext(src, ctx);

    assert.strictEqual(typeof win.hydrateDynamicStyles, 'function');
    win.hydrateDynamicStyles(doc);

    assert.strictEqual(bar.style.width, '42.5%');
    assert.strictEqual(clampedBar.style.width, '100%');
    assert.strictEqual(badBar.style.width, undefined);
    assert.strictEqual(badge.style.backgroundColor, '#0d6efd');
    assert.strictEqual(badge.style.color, '#ffffff');
    assert.strictEqual(badge.style._props['border-color'], '#198754 !important');
    assert.strictEqual(ev.style._props['--event-color'], '#6610f2');
    assert.strictEqual(ev.style._props['--agenda-color'], '#dc3545');
    assert.strictEqual(evil.style.backgroundColor, undefined);
    assert.strictEqual(evil.style.color, undefined);
    assert.strictEqual(evil.style.borderColor, undefined);
    assert.strictEqual(evil.style._props['--event-color'], undefined);
}

function testServiceOnlineFieldsVisibility(viewRelPath) {
    const viewSrc = fs.readFileSync(path.join(rootPath, viewRelPath), 'utf8');
    const marker = '// Format of Service: Show/hide online fields based on format selection';
    const start = viewSrc.indexOf(marker);
    const end = viewSrc.indexOf('</script>', start);
    assert(start !== -1 && end !== -1, `Unable to locate online fields IIFE in ${viewRelPath}`);
    const snippet = viewSrc.slice(start, end);

    const radioInPerson = makeElement('input', { type: 'radio', name: 'format_of_service', value: 'In-person', checked: true });
    const radioHybrid = makeElement('input', { type: 'radio', name: 'format_of_service', value: 'Hybrid' });
    const radioOnline = makeElement('input', { type: 'radio', name: 'format_of_service', value: 'Online' });
    const radios = [radioInPerson, radioHybrid, radioOnline];

    const liveViewsInput = makeElement('input', { name: 'online_live_views', value: '' });
    const totalViewsInput = makeElement('input', { name: 'online_total_views', value: '' });
    const platformInput = makeElement('input', { name: 'online_platform', value: '' });

    const field1 = makeElement('div');
    field1.classList.add('ui-hidden');
    field1.querySelectorAll = (sel) => (sel === 'input' ? [liveViewsInput] : []);

    const field2 = makeElement('div');
    field2.classList.add('ui-hidden');
    field2.querySelectorAll = (sel) => (sel === 'input' ? [totalViewsInput, platformInput] : []);

    const fields = [field1, field2];

    const doc = {
        addEventListener() {},
        getElementById() { return null; },
        querySelectorAll(sel) {
            if (sel === 'input[name="format_of_service"]') return radios;
            if (sel === '.online-field') return fields;
            return [];
        },
        querySelector(sel) {
            if (sel === 'input[name="format_of_service"]:checked') {
                return radios.find((r) => r.checked) || null;
            }
            return null;
        },
    };

    const ctx = vm.createContext({ document: doc });
    vm.runInContext(snippet, ctx);

    // Initial In-person state keeps ui-hidden
    assert.strictEqual(field1.classList.contains('ui-hidden'), true);
    assert.strictEqual(field2.classList.contains('ui-hidden'), true);

    // Selecting Hybrid reveals all online metric containers
    radioInPerson.checked = false;
    radioHybrid.checked = true;
    radioHybrid.dispatchEvent({ type: 'change' });
    assert.strictEqual(field1.classList.contains('ui-hidden'), false);
    assert.strictEqual(field2.classList.contains('ui-hidden'), false);

    // Selecting Online keeps them visible
    radioHybrid.checked = false;
    radioOnline.checked = true;
    radioOnline.dispatchEvent({ type: 'change' });
    assert.strictEqual(field1.classList.contains('ui-hidden'), false);
    assert.strictEqual(field2.classList.contains('ui-hidden'), false);

    // Switching back to In-person hides containers and clears metric values
    liveViewsInput.value = '45';
    totalViewsInput.value = '120';
    platformInput.value = 'YouTube';
    radioOnline.checked = false;
    radioInPerson.checked = true;
    radioInPerson.dispatchEvent({ type: 'change' });
    assert.strictEqual(field1.classList.contains('ui-hidden'), true);
    assert.strictEqual(field2.classList.contains('ui-hidden'), true);
    assert.strictEqual(liveViewsInput.value, '');
    assert.strictEqual(totalViewsInput.value, '');
    assert.strictEqual(platformInput.value, '');
}

Promise.all([
    testClergyPersonSearch('Diocese/Views/Clergy/create.php', ''),
    testClergyPersonSearch('Parish/Views/Clergy/index.php', 'request_'),
    Promise.resolve(testFollowupTemplatePreviewAndErrors()),
    Promise.resolve(testDynamicStyleHydration()),
    Promise.resolve(testServiceOnlineFieldsVisibility('Worship/Views/Services/create.php')),
    Promise.resolve(testServiceOnlineFieldsVisibility('Worship/Views/Services/edit.php')),
])
    .then(() => {
        console.log('DOM_XSS_HARNESS_OK');
    })
    .catch((err) => {
        console.error(err);
        process.exit(1);
    });
