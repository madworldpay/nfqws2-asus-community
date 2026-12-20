"""Compile an opt-in live pool from the existing verified single-rule catalog."""
import hashlib
import json
import re
from pathlib import Path
import importlib.util

_spec=importlib.util.spec_from_file_location("orchestrator_seed_parser",Path(__file__).with_name("synthesis_seeds.py"))
_parser=importlib.util.module_from_spec(_spec);_spec.loader.exec_module(_parser)
config_values,words,action=_parser.config_values,_parser.words,_parser.action

PROTOCOLS = {'tls': ('tcp', '--filter-tcp=443', 'tls_client_hello'),
             'http': ('http80', '--filter-tcp=80', 'http_req'),
             'quic': ('udp', '--filter-udp=443', 'quic_initial')}
STOCK = {'zapret-lib.lua', 'zapret-antidpi.lua', 'zapret-auto.lua'}
METHODS = {'tls': {'fake','multisplit','multidisorder','fakedsplit','fakeddisorder','hostfakesplit','pass'},
           'http': {'fake','multisplit','multidisorder','hostfakesplit','http_hostcase','http_methodeol','http_domcase','pass'},
           'quic': {'fake','pass'}}
OPERANDS = {'blob','fake_blob','seqovl_pattern','pattern','fallback'}
LITERAL = re.compile(r'^[A-Za-z0-9_.,:+<>=!\-]+$')


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def compile_pool(files, web_root, shared_root, build_number, lua_root=None):
    pack = web_root + '/zapret2-pack/'
    read = lambda name: json.loads(files[pack+name][0])
    resources, catalog = read('resources.json'), read('catalog.json')
    metadata = {entry['id']: entry for entry in catalog['entries']}
    bundled = {}
    prefix = shared_root + '/defaults/blobs/'
    # Pick a reproducible name when several bundled files have identical bytes.
    for path, (raw, _) in sorted(files.items()):
        if path.startswith(prefix) and re.fullmatch(r'[A-Za-z0-9_.-]+',path[len(prefix):]):
            bundled.setdefault(digest(raw),'/'+path)
    lua_root = lua_root or shared_root+'/factory/lua'
    stock = {name:digest(files[lua_root+'/'+name][0]) for name in sorted(STOCK)}
    result = {'schema_version':1,'build':int(build_number),'stock':stock,'pools':{}}
    for protocol,(collection,selector,payload) in PROTOCOLS.items():
        seen=set();candidates=[]
        for original,row in read(collection+'.json').items():
            entry=metadata.get(original)
            if not entry or entry.get('unavailable'):continue
            try:
                cfg=config_values(row['config']);tokens=words(cfg['NFQWS_ARGS_CUSTOM'])
                if any(cfg.get(k,'') for k in ('NFQWS_ARGS','NFQWS_ARGS_QUIC','NFQWS_ARGS_UDP','NFQWS_EXTRA_ARGS','NFQWS_ARGS_IPSET')):continue
                if not tokens or tokens[0]!=selector:continue
                tokens=tokens[1:]
                # Preserve exact known application-payload semantics. The
                # first live version does not mix multibranch profiles.
                while tokens and tokens[0] in ('--filter-l7='+protocol,'--payload='+payload):tokens=tokens[1:]
                if not 1<=len(tokens)<=4 or any(not t.startswith('--lua-desync=') for t in tokens):continue
                resource_ids={f'RESOURCE_{i+1}':resources[key] for i,key in enumerate(row['resources'])}
                lua=set();definitions={};used={}
                for token in words(cfg.get('NFQWS_BASE_ARGS','')):
                    if token=='--ctrack-disable=0':continue
                    if token.startswith('--lua-init=@'):
                        value=resource_ids[token.split('@',1)[1]]
                        if value['kind']!='lua' or value['name'] not in STOCK or value['sha256']!=stock[value['name']]:raise ValueError('Nonfactory Lua')
                        lua.add(value['name']);continue
                    if not token.startswith('--blob='):raise ValueError('Other global option')
                    name,sep,value=token[len('--blob='):].partition(':')
                    if not sep or name in definitions or not re.fullmatch('[A-Za-z_][A-Za-z0-9_]*',name):raise ValueError('Blob declaration')
                    if value.startswith('@'):
                        item=resource_ids[value[1:]]
                        if item['kind']!='blobs' or item['sha256'] not in bundled:raise ValueError('Blob unavailable')
                        source='@'+bundled[item['sha256']];identity=item['sha256']
                    elif re.fullmatch(r'0x(?:[a-fA-F0-9]{2}){1,128}',value):
                        source=value.lower();identity=digest(bytes.fromhex(value[2:]))
                    else:raise ValueError('Blob format')
                    alias='orch_'+identity[:20];definitions[name]=(alias,source)
                if lua!=STOCK:continue
                chain=[]
                for token in tokens:
                    method,args=action(token)
                    if method not in METHODS[protocol] or any(k in args for k in ('strategy','final','stier','dir','payload')):raise ValueError('Not a single protocol primitive')
                    if int(args.get('repeats','1'))>12 or int(args.get('repeats','1'))<1:raise ValueError('Repeat cost')
                    parts=[method]
                    for arg,value in args.items():
                        if arg in OPERANDS:
                            if value in definitions:
                                alias,source=definitions[value];used[alias]=source;value=alias
                            elif value not in ('fake_default_'+protocol,'fake_default_tls','fake_default_http','fake_default_quic') and not re.fullmatch(r'0x(?:[a-fA-F0-9]{2}){1,128}',value):raise ValueError('Unbound blob')
                        parts.append(arg+('='+value if value else ''))
                    item=':'.join(parts)
                    if not LITERAL.fullmatch(item):raise ValueError('Nonliteral action')
                    chain.append(item)
                key=digest(json.dumps([protocol,chain,sorted(used.items())],separators=(',',':')).encode())[:24]
                if key in seen:continue
                seen.add(key)
                candidates.append({'id':key,'source_id':original,'title':entry['title'],'author':entry['attribution'],
                                   'source_url':entry['source_url'],'actions':chain,'blobs':used,'pass':chain==['pass']})
            except (KeyError,ValueError,TypeError,AttributeError):continue
        # Every protocol has a reference using the pinned stock Lua primitive.
        # Existing catalog identities remain stable when this fallback exists.
        if not any(row['pass'] for row in candidates):
            key=digest(json.dumps([protocol,['pass'],[]],separators=(',',':')).encode())[:24]
            candidates.append({'id':key,'source_id':'stock-pass-'+protocol,'title':'Без обработки (pass)',
                               'author':'zapret2','source_url':'https://github.com/bol-van/zapret2/tree/v1.0.9',
                               'actions':['pass'],'blobs':{},'pass':True})
        candidates.sort(key=lambda c:(c['pass'],len(c['actions']),c['title'].casefold()))
        if len(candidates)<2:raise ValueError('Insufficient '+protocol+' pool')
        result['pools'][protocol]=candidates
    raw=(json.dumps(result,ensure_ascii=False,separators=(',',':'))+'\n').encode()
    if len(raw)>524288:raise ValueError('Live pool too large')
    return raw
