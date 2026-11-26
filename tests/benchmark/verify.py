"""Check persisted UUIDs and titles against the independent frozen replay."""
from hashlib import sha256
from itertools import zip_longest
import json
from pathlib import Path
import sqlite3
import subprocess


def replay_data(data, files, volume, revised=False):
    db=sqlite3.connect(f'file:{data / "replay.sqlite"}?mode=ro', uri=True)
    templates=[(json.loads(payload)['name'],cover) for payload,cover in db.execute('SELECT detail,cover FROM template ORDER BY seq')]
    expected=db.execute('SELECT uuid,seq FROM item WHERE seq<=? ORDER BY uuid',(volume,))
    query="""SELECT LOWER(f.field_cg_uuid_value),n.nid,HEX(n.title)
      FROM node_field_data n JOIN node__field_cg_uuid f ON n.nid=f.entity_id AND f.deleted=0
      WHERE n.type='cgspace_publication' AND n.default_langcode=1
      ORDER BY f.field_cg_uuid_value,n.nid"""
    digest=sha256()
    verified=0
    checked_files=0
    with subprocess.Popen(['mariadb','--quick','-BN','db','-e',query],stdout=subprocess.PIPE,text=True) as proc:
        for source, row in zip_longest(expected,proc.stdout):
            if source is None or row is None:
                raise ValueError('Persisted and expected UUID counts differ')
            uuid,seq=source
            uid,nid,hex_title=row.rstrip('\n').split('\t')
            name,cover=templates[(seq-1)%len(templates)]
            title=f'{name[:180]} [{seq}]'
            if revised and seq%100==0:
                title+=' revised'
            if uid!=uuid or bytes.fromhex(hex_title).decode()!=title:
                raise ValueError(f'Unexpected persisted identity or title for entry {seq}')
            digest.update(f'{uid}\t{nid}\n'.encode())
            verified+=1
            if seq in {1,2,3,volume//2,volume-1,volume}:
                reference=subprocess.check_output(['mariadb','-BN','db','-e',f"""SELECT f.uri FROM node__field_cg_image i
                  JOIN file_managed f ON i.field_cg_image_target_id=f.fid WHERE i.entity_id={int(nid)} AND i.delta=0"""],text=True).strip()
                if cover is None:
                    if reference:
                        raise ValueError(f'Unexpected thumbnail for entry {seq}')
                elif reference!=f'public://cgspace-publications/cover-{seq}.jpg' or sha256((files/reference[9:]).read_bytes()).digest()!=sha256(cover).digest():
                    raise ValueError(f'Unexpected thumbnail, bytes or reference for entry {seq}')
                checked_files+=1
        if proc.wait()!=0:
            raise RuntimeError('Could not stream the saved publications')
    db.close()
    return dict(identities_and_titles=verified,uuid_nid_sha256=digest.hexdigest(),thumbnail_cases=checked_files)
