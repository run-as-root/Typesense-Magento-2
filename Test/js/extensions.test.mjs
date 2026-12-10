// Runs the extension registry script (extensions.phtml) in a vm context.
// Covers how queued component extensions are merged into a component's base object.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const moduleRoot = fileURLToPath(new URL('../../', import.meta.url));
const source = readFileSync(moduleRoot + 'view/frontend/templates/extensions.phtml', 'utf8');
const script = [...source.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(match => match[1]).join('\n');

function createWindow(queue, errors = []) {
    const context = { Object, console: { error: (...args) => errors.push(args) } };
    context.window = context;
    if (queue !== undefined) {
        context.runAsRootTypesenseExtensions = queue;
    }
    vm.createContext(context);
    vm.runInContext(script, context);

    return context;
}

test('adds a method to the tile', () => {
    const context = createWindow([{ component: 'tile', extend: () => ({ foo() { return 1; } }) }]);

    assert.equal(context.runAsRootTypesense.applyExtensions('tile', {}).foo(), 1);
});

test('later extension wins', () => {
    const context = createWindow([
        { component: 'tile', extend: () => ({ foo() { return 1; } }) },
        { component: 'tile', extend: () => ({ foo() { return 2; } }) },
    ]);

    assert.equal(context.runAsRootTypesense.applyExtensions('tile', {}).foo(), 2);
});

test('other components untouched', () => {
    const context = createWindow([{ component: 'tile', extend: () => ({ foo() { return 1; } }) }]);

    assert.equal('foo' in context.runAsRootTypesense.applyExtensions('listing', {}), false);
});

test('getter preserved', () => {
    const context = createWindow([{ component: 'tile', extend: () => ({ get bar() { return this.x; } }) }]);
    const component = context.runAsRootTypesense.applyExtensions('tile', { x: 5 });

    assert.equal(component.bar, 5);
});

test('returns the same base object and passes it to extend', () => {
    let received;
    const context = createWindow([{ component: 'tile', extend: (base) => { received = base; return {}; } }]);
    const base = { x: 1 };

    assert.equal(context.runAsRootTypesense.applyExtensions('tile', base), base);
    assert.equal(received, base);
});

test('missing queue', () => {
    const context = createWindow();
    const base = { x: 1 };

    assert.equal(context.runAsRootTypesense.applyExtensions('tile', base), base);
});

test('entries without an extend function are skipped', () => {
    const context = createWindow([{ component: 'tile' }, { component: 'tile', extend: 'nope' }, null,
        { component: 'tile', extend: () => ({ foo() { return 1; } }) }]);

    assert.equal(context.runAsRootTypesense.applyExtensions('tile', {}).foo(), 1);
});

test('keeps existing namespace keys', () => {
    const context = { Object, console, runAsRootTypesense: { listing: 'kept' } };
    context.window = context;
    vm.createContext(context);
    vm.runInContext(script, context);

    assert.equal(context.runAsRootTypesense.listing, 'kept');
});

test('a throwing extension is reported and skipped, the others still apply', () => {
    const errors = [];
    const context = createWindow([
        { component: 'tile', extend: () => ({ foo() { return 1; } }) },
        { component: 'tile', extend: () => { throw new Error('broken'); } },
        { component: 'tile', extend: () => ({ bar() { return 2; } }) },
    ], errors);
    const base = { x: 1 };

    const component = context.runAsRootTypesense.applyExtensions('tile', base);

    assert.equal(component, base);
    assert.equal(component.foo(), 1);
    assert.equal(component.bar(), 2);
    assert.equal(errors.length, 1);
    assert.match(errors[0][0], /tile/);
    assert.equal(errors[0][1].message, 'broken');
});

test('an extension returning no object is skipped', () => {
    const errors = [];
    const context = createWindow([
        { component: 'tile', extend: () => null },
        { component: 'tile', extend: () => undefined },
        { component: 'tile', extend: () => 'nope' },
        { component: 'tile', extend: () => ({ foo() { return 1; } }) },
    ], errors);

    const component = context.runAsRootTypesense.applyExtensions('tile', { x: 1 });

    assert.equal(component.x, 1);
    assert.equal(component.foo(), 1);
    assert.equal(errors.length, 0);
});

test('an entry registered after the component was built has no effect and does not throw', () => {
    const context = createWindow([]);
    const component = context.runAsRootTypesense.applyExtensions('tile', { x: 1 });

    assert.doesNotThrow(() => {
        context.runAsRootTypesenseExtensions.push({ component: 'tile', extend: () => ({ late() { return 1; } }) });
    });

    assert.equal('late' in component, false);
});
