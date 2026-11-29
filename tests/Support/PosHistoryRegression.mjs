import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const terminalView = await readFile(new URL('../../resources/views/pos/terminal.blade.php', import.meta.url), 'utf8');
const offlineScript = await readFile(new URL('../../resources/js/pos-offline.js', import.meta.url), 'utf8');

test('online sales history is rendered with the initial terminal response', () => {
    const historyStart = terminalView.indexOf('data-pos-online-history-dialog');
    const historyEnd = terminalView.indexOf('</dialog>', historyStart);

    assert.ok(historyStart >= 0, 'The online history drawer must exist.');
    assert.ok(historyEnd > historyStart, 'The online history drawer must be complete.');
    assert.match(terminalView.slice(historyStart, historyEnd), /\$this->recentTransactions/);

    const precedingIsland = terminalView.lastIndexOf('@island', historyStart);
    const precedingIslandEnd = terminalView.lastIndexOf('@endisland', historyStart);
    assert.ok(precedingIsland < precedingIslandEnd, 'History must not be wrapped in an isolated deferred render.');
});

test('history navigation opens the online drawer without an asynchronous refresh race', () => {
    const handlerStart = offlineScript.indexOf("if (view === 'history')");
    const handlerEnd = offlineScript.indexOf("if (view === 'sync')", handlerStart);
    const handler = offlineScript.slice(handlerStart, handlerEnd);

    assert.ok(handlerStart >= 0 && handlerEnd > handlerStart, 'The history navigation handler must exist.');
    assert.match(handler, /root\.dataset\.posOperatingMode === 'offline' \|\| !onlineHistoryDrawer/);
    assert.match(handler, /const onlineHistoryDrawer = root\.querySelector\('\[data-pos-online-history-dialog\]'\)/);
    assert.match(handler, /openDrawer\(historyDrawer, trigger\)/);
    assert.doesNotMatch(handler, /\$island|\$refresh|Promise|refreshHistory/);
});
