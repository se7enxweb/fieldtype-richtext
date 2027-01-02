import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// The scripts of the editor are loaded without the editor: the few things they import are replaced, and the converters
// they register are called directly.
const folder = new URL('../../src/bundle/Resources/public/js/CKEditor/custom-tags/', import.meta.url);
const escape = (text) => String(text).replace(/[&<>"]/g, (sign) => `&#${sign.charCodeAt(0)};`);

const load = (file, customTags) => {
    const source = readFileSync(new URL(file, folder), 'utf8')
        .replace(/^import [\s\S]*?from '[^']+';$/gm, '')
        .replace(/^export default (\w+);$/m, 'return $1;');
    const window = {
        ibexa: {
            helpers: {
                text: { escapeHTML: escape, escapeHTMLAttribute: escape },
                dom: { dangerouslySetInnerHTML: () => {} },
            },
            richText: { customTags },
        },
    };
    const Base = class {
        constructor(editor) {
            this.editor = editor;
        }
    };

    return new Function('window', 'Plugin', 'Command', 'View', 'Widget', 'Element', 'toWidget', 'toWidgetEditable', source)(
        window,
        Base,
        Base,
        Base,
        class {},
        ViewElement,
        (element) => element,
        (element) => element,
    );
};

class ViewElement {
    constructor(attributes, children = []) {
        this.attributes = attributes;
        this.children = children;
    }

    is(type) {
        return type === 'element';
    }

    getAttribute(name) {
        return this.attributes[name];
    }

    getChild(index) {
        return this.children[index];
    }

    getChildren() {
        return this.children[Symbol.iterator]();
    }
}

const converters = (file, customTags) => {
    const found = {};
    const Editing = load(file, customTags);
    const conversion = {
        for: (group) => ({
            elementToElement: (definition) => {
                found[group] = found[group] ?? definition;
            },
        }),
    };

    new Editing({ conversion }).defineConverters();

    return found;
};

const content = () => new ViewElement({ 'data-ezelement': 'ezcontent' });
const values = (entries) =>
    new ViewElement(
        { 'data-ezelement': 'ezconfig' },
        Object.entries(entries).map(([key, data]) => new ViewElement({ 'data-ezvalue-key': key }, [{ data }])),
    );
const read = (file, customTags, name, children) => {
    const writer = { createElement: (type, attributes) => attributes };

    return converters(file, customTags).upcast.model(new ViewElement({ 'data-ezname': name }, children), { writer });
};
const block = 'block-custom-tag/custom-tag-editing.js';
const inline = 'inline-custom-tag/inline-custom-tag-editing.js';
const known = { note: { label: 'A note', attributes: { level: { type: 'string' } } } };

const title = (name) => {
    let header = null;
    const writer = {
        createContainerElement: () => ({}),
        createPositionAt: () => null,
        insert: () => {},
        createUIElement: (type, attributes, render) => {
            header = render.call({ toDomElement: () => ({}) }, null).innerHTML;
        },
    };

    converters(block, known).editingDowncast.view({ getAttribute: () => name }, { writer });

    return header;
};

test('a tag the editor does not offer keeps its values', () => {
    const result = read(block, known, 'other', [content(), values({ author: 'A person', level: 'high' })]);

    assert.deepEqual(result, { customTagName: 'other', values: { author: 'A person', level: 'high' } });
});

test('a tag the editor offers keeps a value that its settings do not define', () => {
    const result = read(block, known, 'note', [content(), values({ level: 'high', removed: 'yes' })]);

    assert.deepEqual(result.values, { level: 'high', removed: 'yes' });
});

test('a tag without content keeps its values', () => {
    assert.deepEqual(read(block, known, 'note', [values({ level: 'high' })]).values, { level: 'high' });
    assert.deepEqual(read(inline, known, 'note', [values({ level: 'high' })]).values, { level: 'high' });
});

test('the form of a tag ignores a value that its settings do not define', () => {
    const Form = load('ui/custom-tag-form-view.js', known);
    const form = Object.create(Form.prototype);
    const set = [];

    form.attributeViews = { level: {} };
    form.childrenData = { attributes: known.note.attributes };
    form.setValueMethods = { string: (view, value) => set.push(value) };
    form.setValues({ level: 'high', removed: 'yes' });

    assert.deepEqual(set, ['high']);
});

test('an inline tag the editor does not offer keeps its values', () => {
    assert.deepEqual(read(inline, known, 'other', [content(), values({ term: 'A term' })]).values, { term: 'A term' });
});

test('a tag the editor does not offer is shown with its name', () => {
    assert.match(title('note'), />\s*A note\s*</);
    assert.match(title('other'), />\s*other\s*</);
    assert.doesNotMatch(title('<img src=x>'), /<img/);
});

test('only a tag with known settings can open them', () => {
    const Settings = load('block-custom-tag/custom-tag-settings-command.js', { ...known, plain: { label: 'Plain' } });
    const enabled = (name) => {
        const selected = name && { name: 'customTag', getAttribute: () => name };
        const command = new Settings({ model: { document: { selection: { getSelectedElement: () => selected } } } });

        command.refresh();

        return command.isEnabled;
    };

    assert.equal(enabled('note'), true);
    assert.equal(enabled('other'), false);
    assert.equal(enabled('plain'), false);
    assert.equal(enabled(null), false);
});
