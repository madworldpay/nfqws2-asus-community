import io
import json
import sqlite3
import tempfile
import unittest
from contextlib import closing
from pathlib import Path
from unittest.mock import patch
import feedback as app


class FeedbackTests(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.db = Path(folder.name)/'test.sqlite'
        app.initialize(self.db)
        self.service = app.application(self.db)
        self.example = dict(schema=1, key='a'*64, vote='up', build=160, platform='asus-entware',
                            model='RT-AX86U', firmware='3.0.0.6.102.10', topic='', comment='')

    def request(self, data=None, **extra):
        if data is None:
            data=self.example
        raw=data if isinstance(data,bytes) else json.dumps(data,ensure_ascii=False).encode()
        env={'CONTENT_LENGTH':str(len(raw)),'CONTENT_TYPE':'application/json','PATH_INFO':app.PATH,
             'REQUEST_METHOD':'POST','wsgi.input':io.BytesIO(raw),app.HEADER:'f'*32}
        status=[]
        reply=json.loads(b''.join(self.service({**env,**extra},lambda s,h:status.append(int(s.split()[0])))))
        self.assertNotIn('comment',reply)
        self.assertNotIn('key',reply)
        if status[0]==200:
            self.assertEqual(reply['submission_id'],env[app.HEADER])
            self.assertEqual(reply['code'],'vote_saved')
        return status[0]

    def test_vote_can_be_corrected_and_comments_removed(self):
        self.assertEqual(self.request(),200)
        for note in ['','При удалении: операция занята','При удалении: операция занята']:
            self.assertEqual(self.request(dict(self.example,vote='down',topic='remove',comment=note)),200)
        data=app.summary(self.db,160,True)
        self.assertEqual(data['builds'][0]['total'],1)
        self.assertEqual(data['problems'][0]['topic'],'remove')
        self.assertEqual(len(data['comments']),1)
        self.assertFalse('comments' in app.summary(self.db,160))
        self.assertEqual(self.request(),200)
        self.assertFalse(app.summary(self.db,160,True)['comments'])
        self.assertFalse(app.summary(self.db,160)['problems'])

    def test_optional_details_and_statistics_by_installed_build(self):
        for topic in app.TOPICS:
            self.assertEqual(self.request(dict(self.example,vote='down',topic=topic)),200)
        self.assertEqual(self.request(dict(self.example,build=159)),200)
        self.assertEqual(self.request(dict(self.example,platform='keenetic-entware',key='c'*64,
                                           model='KN-1711',firmware='4.02.A.10.0-0')),200)
        result=app.summary(self.db,None)['builds']
        self.assertEqual([(r['build'],r['total']) for r in result],[(160,2),(159,1)])
        self.assertEqual(sum(r['reports'] for r in app.summary(self.db,160)['problems']),1)
        self.assertEqual(self.request(dict(self.example,vote='down',comment='😀'*500)),200)
        self.assertEqual(self.request(dict(self.example,model=None,firmware=None)),200)

    def test_closed_schema_and_no_public_read_api(self):
        for overrides in ({'ip':'private'},{'build':True},{'key':'wrong'},{'topic':'update'},
                          {'topic':'strategy-7','vote':'down'},{'comment':'unexpected'},
                          {'vote':'down','comment':'x'*501},{'comment':'a\x00b','vote':'down'},
                          {'firmware':'secret text'},{'model':'<script>'},{'vote':[]}):
            self.assertEqual(self.request(dict(self.example,**overrides)),422)
        for raw in [b'{}',b'\xff',b'{"schema":1,"schema":1}',b' '*4097]:
            self.assertEqual(self.request(raw),422)
        for fields in [{'PATH_INFO':'/summary'},{'REQUEST_METHOD':'GET'},{'QUERY_STRING':'build=160'},
                       {'CONTENT_TYPE':'text/plain'},{app.HEADER:''},{'HTTP_TRANSFER_ENCODING':'chunked'}]:
            self.assertGreaterEqual(self.request(**fields),400)
        self.assertFalse(app.summary(self.db,None)['builds'])

    def test_unavailable_database_does_not_confirm_a_vote(self):
        before=app.summary(self.db,None)
        with patch.object(app,'save',side_effect=sqlite3.OperationalError('busy')):
            self.assertEqual(self.request(),503)
        self.assertEqual(app.summary(self.db,None),before)

    def test_only_comments_expire(self):
        self.assertEqual(self.request(dict(self.example,vote='down',topic='update',comment='не обновляется')),200)
        with closing(sqlite3.connect(self.db)) as db,db:
            db.execute('UPDATE votes SET updated=0')
        self.assertEqual(self.request(dict(self.example,key='d'*64)),200)
        result=app.summary(self.db,160,True)
        self.assertFalse(result['comments'])
        self.assertEqual(result['builds'][0]['total'],2)
        self.assertEqual(result['problems'][0]['reports'],1)


if __name__ == '__main__':
    unittest.main()
