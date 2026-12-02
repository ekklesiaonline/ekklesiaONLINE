class FakeElement {
    constructor(tagName) {
        this.tagName = String(tagName || 'div').toUpperCase();
        this.children = [];
        this.parentNode = null;
        this.attributes = {};
        this.listeners = {};
        this.value = '';
        this.textContent = '';
        this.required = false;
        this.id = '';
        this.validationMessage = '';
        this._classes = new Set();
        const self = this;
        this.classList = {
            add: function (...classes) {
                classes.forEach((name) => self._classes.add(name));
                self._syncClassName();
            },
            remove: function (...classes) {
                classes.forEach((name) => self._classes.delete(name));
                self._syncClassName();
            },
            contains: function (name) {
                return self._classes.has(name);
            },
        };
    }

    set className(value) {
        this._classes = new Set(String(value || '').split(/\s+/).filter(Boolean));
    }

    get className() {
        return Array.from(this._classes).join(' ');
    }

    _syncClassName() {
        this.attributes.class = this.className;
    }

    appendChild(child) {
        if (child instanceof FakeElement) {
            child.parentNode = this;
        }
        this.children.push(child);
        return child;
    }

    replaceChildren(...children) {
        this.children = [];
        children.forEach((child) => this.appendChild(child));
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
        if (name === 'id') {
            this.id = String(value);
        }
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    addEventListener(type, listener) {
        if (!this.listeners[type]) {
            this.listeners[type] = [];
        }
        this.listeners[type].push(listener);
    }

    dispatchEvent(event) {
        if (!event.target) {
            event.target = this;
        }
        (this.listeners[event.type] || []).forEach((listener) => listener.call(this, event));
        return true;
    }

    contains(node) {
        if (node === this) {
            return true;
        }
        let current = node;
        while (current && current.parentNode) {
            if (current.parentNode === this) {
                return true;
            }
            current = current.parentNode;
        }
        return false;
    }

    querySelectorAll(selector) {
        const results = [];
        const matches = (element) => {
            if (selector === '[role="option"]') {
                return element.getAttribute('role') === 'option';
            }
            if (selector.charAt(0) === '.') {
                return element.classList.contains(selector.slice(1));
            }
            if (selector.charAt(0) === '#') {
                return element.id === selector.slice(1);
            }
            return element.tagName.toLowerCase() === selector.toLowerCase();
        };
        const visit = (node) => {
            if (!(node instanceof FakeElement)) {
                return;
            }
            if (matches(node)) {
                results.push(node);
            }
            node.children.forEach(visit);
        };
        this.children.forEach(visit);
        return results;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }

    focus() {
        if (document.activeElement === this) {
            return;
        }
        document.activeElement = this;
        this.dispatchEvent({ type: 'focus' });
    }

    select() {}
    scrollIntoView() {}

    setCustomValidity(message) {
        this.validationMessage = String(message || '');
    }

    reportValidity() {
        return this.validationMessage === '';
    }
}

class FakeDocument {
    constructor() {
        this.elements = {};
        this.listeners = {};
        this.activeElement = null;
        this.documentElement = new FakeElement('html');
        this.body = new FakeElement('body');
    }

    getElementById(id) {
        return this.elements[id] || null;
    }

    createElement(tagName) {
        return new FakeElement(tagName);
    }

    createTextNode(text) {
        return { nodeType: 3, textContent: String(text || '') };
    }

    addEventListener(type, listener) {
        if (!this.listeners[type]) {
            this.listeners[type] = [];
        }
        this.listeners[type].push(listener);
    }

    dispatchEvent(event) {
        (this.listeners[event.type] || []).forEach((listener) => listener.call(this, event));
        return true;
    }

    querySelectorAll() {
        return [];
    }
}

const document = new FakeDocument();
const window = { document };

function registerElement(id, tagName) {
    const element = new FakeElement(tagName || 'div');
    element.setAttribute('id', id);
    document.elements[id] = element;
    return element;
}

const emailInput = registerElement('registerEmail', 'input');
const usernameInput = registerElement('registerUsername', 'input');
const parishIdInput = registerElement('registerParish', 'input');
const parishLookupInput = registerElement('registerParishLookup', 'input');
const parishDropdown = registerElement('registerParishDropdown');
const parishListbox = registerElement('registerParishListbox');
const parishStatus = registerElement('registerParishStatus');
const parishError = registerElement('registerParishError');
const dioceseLookupInput = registerElement('registerDioceseLookup', 'input');
const dioceseDropdown = registerElement('registerDioceseDropdown');
const dioceseListbox = registerElement('registerDioceseListbox');
const dioceseStatus = registerElement('registerDioceseStatus');
const dioceseSearchArea = registerElement('dioceseSearchArea');
const selectedDioceseCard = registerElement('selectedDioceseCard');
const selectedDioceseName = registerElement('selectedDioceseName');
const selectedDioceseMeta = registerElement('selectedDioceseMeta');
const changeDioceseBtn = registerElement('changeDioceseBtn', 'button');
const parishSearchArea = registerElement('parishSearchArea');
const selectedParishCard = registerElement('selectedParishCard');
const selectedParishName = registerElement('selectedParishName');
const selectedParishAddressRow = registerElement('selectedParishAddressRow');
const selectedParishAddress = registerElement('selectedParishAddress');
const selectedParishMeta = registerElement('selectedParishMeta');
const changeParishBtn = registerElement('changeParishBtn', 'button');
const form = registerElement('selfRegisterForm', 'form');

parishDropdown.classList.add('d-none');
parishStatus.classList.add('d-none');
dioceseDropdown.classList.add('d-none');
dioceseStatus.classList.add('d-none');
selectedDioceseCard.classList.add('d-none');
selectedParishCard.classList.add('d-none');
parishDropdown.appendChild(parishListbox);
parishDropdown.appendChild(parishStatus);
dioceseDropdown.appendChild(dioceseListbox);
dioceseDropdown.appendChild(dioceseStatus);
dioceseSearchArea.appendChild(dioceseLookupInput);
dioceseSearchArea.appendChild(dioceseDropdown);
selectedDioceseCard.appendChild(changeDioceseBtn);
parishSearchArea.appendChild(selectedDioceseCard);
parishSearchArea.appendChild(dioceseSearchArea);
parishSearchArea.appendChild(parishLookupInput);
parishSearchArea.appendChild(parishDropdown);
selectedParishCard.appendChild(changeParishBtn);
document.body.appendChild(parishSearchArea);
document.body.appendChild(selectedParishCard);
document.body.appendChild(form);

(function runRegistrationScript() {
    // Replaced verbatim with the rendered inline registration script by RegistrationParishViewTest.
    __REGISTRATION_SCRIPT__();
})();

function visible(element) {
    return !element.classList.contains('d-none');
}

function assertHarness(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

function optionCount() {
    return parishListbox.querySelectorAll('[role="option"]').length;
}

function dioceseOptionCount() {
    return dioceseListbox.querySelectorAll('[role="option"]').length;
}

parishLookupInput.focus();
const focusOptions = optionCount();
assertHarness(visible(parishDropdown), 'blank focus did not open the parish dropdown');
assertHarness(visible(parishListbox), 'blank focus did not show the parish listbox');
assertHarness(focusOptions === 8, 'blank focus rendered ' + focusOptions + ' options instead of 8');
assertHarness(parishLookupInput.getAttribute('aria-expanded') === 'true', 'blank focus did not set aria-expanded');

dioceseLookupInput.focus();
const dioceseFocusOptions = dioceseOptionCount();
assertHarness(visible(dioceseDropdown), 'blank focus did not open the diocese dropdown');
assertHarness(visible(dioceseListbox), 'blank focus did not show the diocese listbox');
assertHarness(dioceseFocusOptions === 2, 'blank focus rendered ' + dioceseFocusOptions + ' diocese options instead of 2');
assertHarness(!visible(parishDropdown), 'diocese focus left the parish dropdown open');
assertHarness(parishLookupInput.getAttribute('aria-expanded') === 'false', 'diocese focus did not collapse the parish combobox');
assertHarness(dioceseListbox.querySelectorAll('[role="option"]').every((option) => option.tabIndex === -1), 'diocese options remained in the keyboard tab order');

const texasDioceseOption = dioceseListbox.querySelectorAll('[role="option"]')[0];
texasDioceseOption.dispatchEvent({ type: 'click' });
const filteredParishOptions = optionCount();
assertHarness(visible(selectedDioceseCard), 'selecting a diocese did not show the selected-diocese card');
assertHarness(!visible(dioceseSearchArea), 'selecting a diocese did not hide the diocese search area');
assertHarness(selectedDioceseName.textContent === 'Texas', 'selecting a diocese did not populate the selected-diocese name');
assertHarness(filteredParishOptions === 5, 'selecting Texas rendered ' + filteredParishOptions + ' parish options instead of 5');
assertHarness(visible(parishDropdown), 'selecting a diocese did not open the filtered parish dropdown');

changeDioceseBtn.dispatchEvent({ type: 'click' });
const changedDioceseOptions = dioceseOptionCount();
assertHarness(!visible(selectedDioceseCard), 'Change did not hide the selected-diocese card');
assertHarness(visible(dioceseSearchArea), 'Change did not restore the diocese search area');
assertHarness(visible(dioceseDropdown), 'Change did not reopen the diocese dropdown');
assertHarness(changedDioceseOptions === 2, 'Change rendered ' + changedDioceseOptions + ' diocese options instead of 2');
assertHarness(!visible(parishDropdown), 'Change did not close the parish dropdown while changing the diocese');

parishLookupInput.focus();
assertHarness(!visible(dioceseDropdown), 'parish focus left the diocese dropdown open');
assertHarness(dioceseLookupInput.getAttribute('aria-expanded') === 'false', 'parish focus did not collapse the diocese combobox');
assertHarness(visible(parishDropdown), 'parish focus did not reopen the parish dropdown');

const firstOption = parishListbox.querySelectorAll('[role="option"]')[0];
firstOption.dispatchEvent({ type: 'click' });
assertHarness(parishIdInput.value === '1', 'selecting the first option did not set the hidden parish id');
assertHarness(!visible(parishDropdown), 'selecting a parish did not close the dropdown');
assertHarness(visible(selectedParishCard), 'selecting a parish did not show the selected-parish card');
assertHarness(!visible(parishSearchArea), 'selecting a parish did not hide the search area');

changeParishBtn.dispatchEvent({ type: 'click' });
document.dispatchEvent({ type: 'click', target: changeParishBtn });
const changeOptions = optionCount();
assertHarness(parishLookupInput.value === '', 'Change did not restore a blank search field');
assertHarness(visible(parishDropdown), 'Change did not reopen the parish dropdown');
assertHarness(visible(parishListbox), 'Change did not show the parish listbox');
assertHarness(changeOptions === 8, 'Change rendered ' + changeOptions + ' options instead of 8');
assertHarness(parishLookupInput.getAttribute('aria-expanded') === 'true', 'Change did not set aria-expanded');

parishLookupInput.value = 'Austin TX';
parishLookupInput.dispatchEvent({ type: 'input' });
const postalAliasOptions = optionCount();
assertHarness(postalAliasOptions === 3, 'postal alias query rendered ' + postalAliasOptions + ' options instead of 3');

parishLookupInput.value = '12';
parishLookupInput.dispatchEvent({ type: 'input' });
assertHarness(optionCount() === 0, 'two unfiltered UEID digits rendered parish options');
assertHarness(parishStatus.textContent.length > 0, 'two unfiltered UEID digits did not show the type-more-digits status');

console.log(JSON.stringify({
    focusOptions,
    changeOptions,
    postalAliasOptions,
    dioceseFocusOptions,
    filteredParishOptions,
    changedDioceseOptions,
    numericStatus: parishStatus.textContent,
}));
