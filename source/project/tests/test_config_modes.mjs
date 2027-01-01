import assert from 'node:assert/strict';
import {parseConfig, formatConfig} from '../webui/web/src/utils/configParser.ts';

const list = '--hostlist=/opt/etc/nfqws2/lists/menu-user.list';
const ex = '--hostlist-exclude=/opt/etc/nfqws2/lists/menu-exclude.list';
const ip = '--ipset-exclude=/opt/etc/nfqws2/lists/menu-ipset_exclude.list';
const auto = list + ' ' + ex + ' ' + ip + ' --hostlist-auto=/opt/etc/nfqws2/lists/auto.list';
const value = (config) => parseConfig(config).NFQWS_EXTRA_ARGS;
const header = 'MODE_LIST="'+list+'"\nMODE_ALL="'+ex+'"\nMODE_AUTO="'+auto+' '+ex+' '+ip+'"\n';
for (const [extra, expected] of [['', 'MODE_ALL'], [ex, 'MODE_ALL'], [list, 'MODE_LIST'],
    [auto, 'MODE_AUTO'], ['$MODE_AUTO', 'MODE_AUTO'], ['${MODE_LIST}', 'MODE_LIST'],
    [ex + ' ' + ip, 'MODE_ALL']]) {
  const cfg = header + 'NFQWS_EXTRA_ARGS="'+extra+'"\n';
  assert.equal(value(cfg), expected, extra);
}
assert.equal(value(''), 'MODE_AUTO');
let active = header + 'NFQWS_EXTRA_ARGS="$MODE_LIST"\n';
for (const mode of ['MODE_AUTO','MODE_LIST','MODE_AUTO']) {
  active = formatConfig(active, {...parseConfig(active),NFQWS_EXTRA_ARGS:mode}, ['NFQWS_EXTRA_ARGS']);
  assert.equal(value(active), mode);
  if (mode === 'MODE_AUTO') {
    assert.equal(active.split('\n').find(line => line.startsWith('MODE_AUTO=')), 'MODE_AUTO="'+auto+'"');
  }
}
assert.equal(value('MODE_LIST="'+list+'"\nMODE_AUTO="$MODE_LIST --hostlist-auto=/opt/etc/nfqws2/lists/auto.list"\nNFQWS_EXTRA_ARGS="'+list+' --hostlist-auto=/opt/etc/nfqws2/lists/auto.list"'), 'MODE_AUTO');
