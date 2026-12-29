import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const source = readFileSync(new URL('../core/js/poll.js', import.meta.url), 'utf8');
const direct = '/logs/direct.log';
const folderLog = '/folder/web.log';
const archive = 'LogHog/Backup/saved';
const metadata = { Group: '', size: 10 };

for (const forceRefresh of [false, true]) {
    test(`polling reconciles removed and recreated logs (forced refresh: ${forceRefresh})`, () => {
        const initial = { [direct]: metadata, [folderLog]: metadata };
        const tabs = new Set(Object.keys(initial));
        const notice = { style: { display: 'none' } };
        let snapshot;
        let requested;
        const context = createContext({
            console, performance,
            $: {
                ajax: ({ success }) => success(snapshot),
                inArray: (value, array) => array.indexOf(value),
                isEmptyObject: data => Object.keys(data).length === 0,
            },
            document: { getElementById: () => notice },
            currentVersion: '9.0.4', formKey: 'test', firstLoad: false,
            fileData: initial, arrayOfData1: initial,
            arrayOfDataMain: { ...initial, [archive]: {} },
            lineCountFromJS: 'true', logsToHide: [],
            pollRefreshAllBool: String(forceRefresh), pollRefreshAll: 0,
            counterForPollForceRefreshAll: 0,
            handleError: () => false, getArrayOfGroups: () => [],
            updateGroupsOnTabs() {}, removeOldGroups() {}, addToGroupTab() {},
            filterIdText: path => path,
            removeLogByName: path => tabs.delete(path),
        });
        runInContext(source, context);
        Object.assign(context, {
            hideNoticeBarIfThere() {},
            updateAllRefreshCounter() {},
            update() {},
            pollThree: updates => { requested = Object.keys(updates); },
        });

        snapshot = { [folderLog]: metadata };
        context.pollTwo();
        assert.deepEqual([...tabs], [folderLog]);
        assert.equal(Object.hasOwn(context.arrayOfDataMain, direct), false);
        assert.equal(requested.includes(direct), false);

        snapshot = [];
        context.pollTwo();
        assert.equal(tabs.size, 0);
        assert.deepEqual(Object.keys(context.arrayOfDataMain), [archive]);
        assert.deepEqual(Object.keys(context.arrayOfData1), []);
        assert.deepEqual(requested, []);

        snapshot = initial;
        context.pollTwo();
        assert.deepEqual(new Set(requested), new Set([direct, folderLog]));
    });
}
