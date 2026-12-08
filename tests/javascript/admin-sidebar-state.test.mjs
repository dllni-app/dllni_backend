import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const provider = readFileSync(new URL('../../app/Providers/Filament/AdminPanelProvider.php', import.meta.url), 'utf8');
const method = provider.split('private function sidebarDefaultsScript()')[1].split('private function alertSoundPoller()')[0];
const script = method.match(/<script>([\s\S]*?)<\/script>/)[1];

function setup(stored, initialStore) {
    const key = 'filament:sidebar:collapsed_groups';
    const storage = new Map(stored === undefined ? [] : [[key, stored]]);
    const listeners = new Map();
    let sidebar = initialStore;
    const jobs = [];
    const context = {
        localStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
        window: { Alpine: { store: () => sidebar } },
        document: { addEventListener: (event, callback) => listeners.set(event, callback) },
        queueMicrotask: (callback) => jobs.push(callback),
    };
    runInNewContext(script, context);
    return {
        stored: () => JSON.parse(storage.get(key)),
        initialize: (store) => {
            sidebar = store;
            listeners.get('alpine:init')?.();
            jobs.forEach((job) => job());
        },
    };
}

for (const [name, stored] of [
    ['missing', undefined],
    ['null', 'null'],
    ['legacy null string', '"null"'],
    ['malformed', '{broken'],
    ['non-array', '{"collapsed":true}'],
]) {
    test('initializes ' + name + ' persisted state before login Alpine initialization', () => {
        const state = setup(stored);
        assert.deepEqual(state.stored(), []);
        const sidebar = { collapsedGroups: null };
        state.initialize(sidebar);
        assert.equal(Array.isArray(sidebar.collapsedGroups), true);
        assert.equal(sidebar.collapsedGroups.length, 0);
    });
}

test('preserves existing collapse choices including an empty array', () => {
    for (const choices of [[], ['Restaurants', 'Cleaning']]) {
        const sidebar = { collapsedGroups: choices };
        const state = setup(JSON.stringify(choices), sidebar);
        assert.deepEqual(state.stored(), choices);
        assert.strictEqual(sidebar.collapsedGroups, choices);
    }
});

test('repairs an already-initialized SPA store without clearing saved preferences', () => {
    const sidebar = { collapsedGroups: null };
    setup('["Restaurants"]', sidebar);
    assert.equal(Array.isArray(sidebar.collapsedGroups), true);
    assert.equal(JSON.stringify(sidebar.collapsedGroups), '["Restaurants"]');
});
