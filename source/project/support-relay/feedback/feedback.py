"""Build votes. The network endpoint is write-only. Run 'summary' on the host."""
import argparse
import hashlib
import json
import os
import re
import sqlite3
import time
from contextlib import closing
from pathlib import Path
from wsgiref.simple_server import WSGIRequestHandler, make_server

PATH = '/nfqws-support/v1/feedback'
HEADER = 'HTTP_X_NFQWS2_SUBMISSION_ID'
FIELDS = {'schema', 'key', 'build', 'platform', 'model', 'firmware', 'vote', 'topic', 'comment'}
PLATFORMS = {'asus-entware', 'keenetic-entware', 'openwrt'}
TOPICS = {'','update','install','remove','rollback','engine','panel','config','lists','import','blobs','devices','generator','picker','orchestrator','automation','video','dns','mtproto','ark','dpi','sites','ip_health','restart','logs','share','diagnostics','other'}
MAX_BYTES = 4096


def parse(raw):
    data = json.loads(raw.decode('utf-8'), object_pairs_hook=unique)
    if not isinstance(data, dict) or set(data) != FIELDS:
        raise ValueError('schema')
    if type(data['schema']) is not int or data['schema'] != 1:
        raise ValueError('version')
    if type(data['build']) is not int or not 1 <= data['build'] <= 999999999:
        raise ValueError('build')
    if data['platform'] not in PLATFORMS or data['topic'] not in TOPICS:
        raise ValueError('category')
    if data['vote'] not in ('up','down') or not re.fullmatch('[a-f0-9]{64}',data['key']):
        raise ValueError('vote')
    for field, pattern in [('model',r'[A-Za-z0-9][A-Za-z0-9 ._()/+-]{0,79}'),
                           ('firmware',r'[0-9][0-9A-Za-z._+-]{0,63}')]:
        if data[field] is not None and not re.fullmatch(pattern, data[field]):
            raise ValueError(field)
    note = data['comment']
    if not isinstance(note,str) or len(note)>500 or re.search(r'[\x00-\x08\x0b-\x1f\x7f]',note):
        raise ValueError('comment')
    note.encode('utf-8')
    if data['vote']=='up' and (data['topic'] or note):
        raise ValueError('unexpected details')
    return data


def unique(pairs):
    result = dict(pairs)
    if len(result)!=len(pairs):
        raise ValueError('duplicate')
    return result


def initialize(db):
    with closing(sqlite3.connect(db)) as conn:
        conn.execute('PRAGMA journal_mode=WAL')
        conn.execute('''CREATE TABLE IF NOT EXISTS votes(
            build INTEGER NOT NULL, voter BLOB NOT NULL,
            vote TEXT NOT NULL CHECK(vote IN ('up','down')),
            platform TEXT NOT NULL, model TEXT, firmware TEXT,
            topic TEXT NOT NULL, comment TEXT NOT NULL, updated INTEGER NOT NULL,
            PRIMARY KEY(build,voter)) WITHOUT ROWID''')
        conn.execute('CREATE INDEX IF NOT EXISTS updated_idx ON votes(updated)')


def save(db, data):
    now = int(time.time())
    voter = hashlib.sha256(bytes.fromhex(data['key'])).digest()
    with closing(sqlite3.connect(db,timeout=2)) as conn, conn:
        conn.execute('PRAGMA secure_delete=ON')
        conn.execute('PRAGMA max_page_count=65536')
        conn.execute('BEGIN IMMEDIATE')
        conn.execute('''UPDATE votes SET comment='' WHERE updated<? AND comment<>'' ''',
                     (now-90*86400,))
        conn.execute('''INSERT INTO votes(build,voter,vote,platform,model,firmware,topic,comment,updated)
            VALUES (:build,:voter,:vote,:platform,:model,:firmware,:topic,:comment,:updated)
            ON CONFLICT(build,voter) DO UPDATE SET
              vote=excluded.vote,platform=excluded.platform,model=excluded.model,
              firmware=excluded.firmware,topic=excluded.topic,comment=excluded.comment,
              updated=excluded.updated''',dict(data,voter=voter,updated=now))


def application(db):
    def handle(env, respond):
        def answer(status,code):
            result={'state':'accepted' if status==200 else 'invalid','code':code,
                    'submission_id':submission}
            body=json.dumps(result).encode()
            respond(str(status)+' '+{200:'OK',404:'Not Found',422:'Unprocessable Entity',
                                      503:'Service Unavailable'}[status],
                    [('Content-Type','application/json'),('Cache-Control','no-store'),
                     ('Content-Length',str(len(body)))])
            return [body]
        submission=env.get(HEADER,'')
        if not re.fullmatch('[a-f0-9]{32}',submission):
            submission=''
            return answer(422,'invalid_request')
        if env.get('PATH_INFO')!=PATH or env.get('REQUEST_METHOD')!='POST' or env.get('QUERY_STRING'):
            return answer(404,'invalid_request')
        size=env.get('CONTENT_LENGTH','')
        if (env.get('CONTENT_TYPE')!='application/json' or env.get('HTTP_TRANSFER_ENCODING')
                or not re.fullmatch('[1-9][0-9]{0,3}',size) or int(size)>MAX_BYTES):
            return answer(422,'invalid_request')
        try:
            raw=env['wsgi.input'].read(int(size))
            if len(raw)!=int(size):
                raise ValueError('truncated')
            data=parse(raw)
        except (ValueError,TypeError,RecursionError):
            return answer(422,'invalid_request')
        try:
            save(db,data)
        except sqlite3.Error:
            return answer(503,'busy')
        return answer(200,'vote_saved')
    return handle


def summary(db,build,comments=False):
    with closing(sqlite3.connect(db.as_uri()+'?mode=ro',uri=True)) as conn:
        conn.row_factory=sqlite3.Row
        rows=conn.execute("""SELECT build, count(*) total, sum(vote='up') positive,
            sum(vote='down') negative,round(100.0*sum(vote='up')/count(*),1) positive_percent
            FROM votes WHERE (? IS NULL OR build=?) GROUP BY build ORDER BY build DESC""",(build,build))
        result={'builds':[dict(r) for r in rows]}
        groups=conn.execute("""SELECT build,platform,model,firmware,topic,count(*) reports
            FROM votes WHERE vote='down' AND (? IS NULL OR build=?)
            GROUP BY build,platform,model,firmware,topic ORDER BY build DESC,reports DESC""",(build,build))
        result['problems']=[dict(r) for r in groups]
        if comments:
            notes=conn.execute("""SELECT build,platform,model,firmware,topic,comment FROM votes
                WHERE vote='down' AND comment<>'' AND updated>=? AND (? IS NULL OR build=?)
                ORDER BY updated DESC LIMIT 100""",(int(time.time())-90*86400,build,build))
            result['comments']=[dict(r) for r in notes]
        return result


class QuietHandler(WSGIRequestHandler):
    def log_message(self,*args):
        pass

    def setup(self):
        self.request.settimeout(8)
        super().setup()


if __name__=='__main__':
    os.umask(0o077)
    parser=argparse.ArgumentParser()
    parser.add_argument('action',choices=['serve','summary'])
    parser.add_argument('--db',type=Path,default=Path('/data/votes.sqlite'))
    parser.add_argument('--build',type=int)
    parser.add_argument('--comments',action='store_true')
    parser.add_argument('--bind',default='127.0.0.1')
    args=parser.parse_args()
    if args.action=='summary':
        print(json.dumps(summary(args.db.resolve(),args.build,args.comments),ensure_ascii=False,indent=2))
    else:
        initialize(args.db)
        with make_server(args.bind,8876,application(args.db),handler_class=QuietHandler) as server:
            server.serve_forever()
