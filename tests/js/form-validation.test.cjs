const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/assets/js/form-validation.js', 'utf8');

function render(errors, name) {
    const classes = new Set();
    const notes = [];
    const parent = {
        matches: () => false,
        querySelectorAll: () => notes,
        append: (note) => notes.push(note),
    };
    class HTMLInputElement {}
    class HTMLTextAreaElement {}
    class HTMLSelectElement {
        constructor() {
            this.name = name;
            this.parentElement = parent;
            this.validity = { valid: true };
            this.classList = { add: (value) => classes.add(value), remove: (value) => classes.delete(value) };
        }
        getAttribute() { return null; }
        setAttribute() {}
    }
    const field = new HTMLSelectElement();
    const document = {
        getElementById: () => ({ textContent: JSON.stringify(errors) }),
        querySelectorAll: () => [field],
        addEventListener: () => {},
        createElement: () => ({ dataset: {} }),
    };

    vm.runInNewContext(source, { document, HTMLInputElement, HTMLSelectElement, HTMLTextAreaElement });
    return { classes, notes };
}

test('built-in property names are not treated as validation errors', () => {
    for (const errors of [{}, []]) {
        for (const name of ['sort', 'toString', 'constructor']) {
            const result = render(errors, name);
            assert.equal(result.classes.has('has-input-error'), false);
            assert.equal(result.notes.length, 0);
        }
    }
});

test('a real error for sort is still shown', () => {
    const result = render({ sort: 'Giá trị sắp xếp không hợp lệ.' }, 'sort');
    assert.equal(result.classes.has('has-input-error'), true);
    assert.equal(result.notes[0].textContent, 'Giá trị sắp xếp không hợp lệ.');
});
