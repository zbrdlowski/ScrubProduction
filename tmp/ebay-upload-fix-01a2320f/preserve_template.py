from pathlib import Path
import copy, hashlib, json, re, zipfile
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

staging=Path(r'F:\www\darkscrub\tmp\ebay-upload-fix-01a2320f')
base=Path(r'F:\www\darkscrub\outputs\01a2320f-c7c0-75c2-bcd1-77a1d2224bdc')
plan=json.loads((staging/'add_demo_plan.json').read_text(encoding='utf-8'))
source=base/plan['source']; output=base/plan['output']
ns={'s':'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}
rns='http://schemas.openxmlformats.org/officeDocument/2006/relationships'
cell_pattern=rb'<c\b[^>]*(?:/>|>.*?</c>)'
row_pattern=rb'<row\b(?=[^>]*\br="5")[^>]*>.*?</row>'
source_sha=hashlib.sha256(source.read_bytes()).hexdigest()

def sheet_path(z):
    wb=ET.fromstring(z.read('xl/workbook.xml'))
    sheet=next(s for s in wb.find('s:sheets',ns) if s.attrib['name']=='Listings')
    rid=sheet.attrib['{'+rns+'}id']
    rels=ET.fromstring(z.read('xl/_rels/workbook.xml.rels'))
    target=next(r.attrib['Target'] for r in rels if r.attrib['Id']==rid)
    return target.lstrip('/') if target.startswith('/') else 'xl/'+target

def strings(z):
    return [''.join(n.itertext()) for n in ET.fromstring(z.read('xl/sharedStrings.xml'))] if 'xl/sharedStrings.xml' in z.namelist() else []
def value(node,ss):
    if node is None:return None
    t=node.attrib.get('t')
    if t=='inlineStr':return ''.join(node.find('s:is',ns).itertext())
    n=node.find('s:v',ns)
    if n is None or n.text is None:return None
    if t=='s':return ss[int(n.text)]
    if t=='b':return n.text=='1'
    if t=='str':return n.text
    return float(n.text) if '.' in n.text else int(n.text)
def cells(root,row):
    return {c.get('r'):c for c in root.findall(".//s:sheetData/s:row[@r='"+str(row)+"']/s:c",ns)}
def colnum(address):
    n=0
    for ch in re.match(r'[A-Z]+',address).group():n=n*26+ord(ch)-64
    return n

with zipfile.ZipFile(source) as src,zipfile.ZipFile(staging/'authored_add_demo.xlsx') as auth,zipfile.ZipFile(base/'G_Test00001_upload_test_SK.xlsx') as initial:
    target=sheet_path(src);raw=src.read(target);root=ET.fromstring(raw);ss=strings(src)
    ar=ET.fromstring(auth.read(sheet_path(auth)));ass=strings(auth);ac=cells(ar,5)
    ir=ET.fromstring(initial.read(sheet_path(initial)));iss=strings(initial);ic=cells(ir,5)
    original=cells(root,5)
    assert value(original['A5'],ss)=='Revise'
    assert value(original['BL5'],ss)=='EUResponsiblePerson'
    assert value(original['BV5'],ss)=='307312486124'
    assert value(cells(root,4)['A4'],ss)=='*Action(SiteID=eBayMotors|Country=SK|Currency=USD|Version=1193)'
    for addr in ['K5','L5','M5','P5','Q5','S5','W5','AD5','AJ5','AK5']:
        assert plan['cells'][addr]==value(ic.get(addr),iss),(addr,plan['cells'][addr],value(ic.get(addr),iss))
    changed={}
    for address,expected in plan['cells'].items():
        actual=value(ac.get(address),ass)
        assert actual==expected,(address,actual,expected)
        if expected is None:
            changed[address]=b''
            continue
        style=original[address].get('s','0') if address in original else ic[address].get('s','0') if address in ic else '0'
        attrs=f'r="{address}" s="{style}"'
        if isinstance(actual,str):
            newcell=f'<c {attrs} t="inlineStr"><is><t xml:space="preserve">{escape(actual)}</t></is></c>'
        elif isinstance(actual,bool):
            newcell=f'<c {attrs} t="b"><v>{int(actual)}</v></c>'
        else:
            newcell=f'<c {attrs}><v>{actual}</v></c>'
        changed[address]=newcell.encode('utf-8')
    match=re.search(row_pattern,raw,re.S);assert match is not None
    oldrow=match.group()
    rowcells={re.search(rb'\br="([^"]+)"',c).group(1).decode():c for c in re.findall(cell_pattern,oldrow,re.S)}
    for address,rawcell in changed.items():
        if rawcell:rowcells[address]=rawcell
        else:rowcells.pop(address,None)
    newrow=oldrow[:oldrow.index(b'>')+1]+b''.join(rowcells[a] for a in sorted(rowcells,key=colnum))+b'</row>'
    patched=raw[:match.start()]+newrow+raw[match.end():]
    for col,desired in plan['columnWidths'].items():
        idx=colnum(col+'1')
        authoredcol=next(c for c in ar.find('s:cols',ns) if int(c.get('min'))<=idx<=int(c.get('max')))
        width=authoredcol.get('width')
        assert abs(float(width)-desired)<1
        pat=rb'<col\b(?=[^>]*\bmin="'+str(idx).encode()+rb'")(?=[^>]*\bmax="'+str(idx).encode()+rb'")[^>]*/>'
        entries=list(re.finditer(pat,patched));assert len(entries)==1
        newcol=re.sub(rb'\bwidth="[^"]+"',b'width="'+width.encode()+b'"',entries[0].group())
        patched=re.sub(pat,lambda _:newcol,patched,count=1)
    def scrub(blob):
        blob=re.sub(row_pattern,b'',blob,flags=re.S)
        for col in plan['columnWidths']:
            idx=colnum(col+'1')
            blob=re.sub(rb'<col\b(?=[^>]*\bmin="'+str(idx).encode()+rb'")(?=[^>]*\bmax="'+str(idx).encode()+rb'")[^>]*/>',b'',blob)
        return blob
    assert scrub(raw)==scrub(patched),'Unexpected edit outside row 5 and specified column widths'
    assert not output.exists(),'Refusing to overwrite an existing output'
    with zipfile.ZipFile(output,'w') as dst:
        dst.comment=src.comment
        for info in src.infolist():dst.writestr(copy.copy(info),patched if info.filename==target else src.read(info.filename))
    with zipfile.ZipFile(output) as dst:
        assert dst.testzip() is None
        assert dst.namelist()==src.namelist()
        assert [p for p in src.namelist() if src.read(p)!=dst.read(p)]==[target]
        fr=ET.fromstring(dst.read(target));fc=cells(fr,5)
        for address,expected in plan['cells'].items():assert value(fc.get(address),ss)==expected
        for address,node in original.items():
            if address not in plan['cells']:assert ET.tostring(node)==ET.tostring(fc[address]),address
        expected_count=len(original)+sum(a not in original and v is not None for a,v in plan['cells'].items())-sum(a in original and v is None for a,v in plan['cells'].items())
        assert len(fc)==expected_count
        assert fc['K5'].get('t','n')=='n' and value(fc['K5'],ss)==159.99
        assert fc['L5'].get('t','n')=='n' and value(fc['L5'],ss)==2
        assert value(fc.get('BV5'),ss) is None
        assert value(fc.get('R5'),ss) is None
        assert value(fc.get('F5'),ss) is None and value(fc.get('G5'),ss) is None
        assert len(value(fc['E5'],ss))<=80
        required=['A5','B5','C5','E5','I5','K5','L5','M5','N5','O5','P5','Q5','W5','AD5','AI5','AJ5','AK5']
        assert all(value(fc.get(a),ss) not in [None,''] for a in required)
        headers=cells(fr,4)
        aspectcols=[a[:-1] for a,node in headers.items() if str(value(node,ss)).startswith('C:')]
        assert len(aspectcols)==33
        assert all(value(fc.get(c+'5'),ss) not in [None,''] for c in aspectcols)
        assert value(fc['BL5'],ss)=='EUResponsiblePerson'
        assert value(fc['AU5'],ss)=='SE1054ST'
        assert sum(value(cells(fr,row).get('F'+str(row)),ss)=='Compatibility' for row in range(6,12))==6
        assert all(value(cells(fr,row).get('A'+str(row)),ss) is None for row in range(6,12))
        for name in dst.namelist():
            if name.endswith(('.xml','.rels')):ET.fromstring(dst.read(name))
assert hashlib.sha256(source.read_bytes()).hexdigest()==source_sha
report={'output':str(output),'action':'Add','sku':plan['newSKU'],'title':plan['cells']['E5'],
        'price':159.99,'currency':'USD','quantity':2,'item_id_empty':True,'buy_it_now_price_empty':True,
        'specifics_preserved':33,'compatibility_rows_preserved':6,'gpsr_code':'EUResponsiblePerson',
        'required_fields_complete':True,'description_present':True,'photo_url_present':True,
        'source_unchanged':True,'all_other_xml_parts_identical':True,'zip_and_xml_valid':True,
        'changed_cells':list(plan['cells']),'sha256':hashlib.sha256(output.read_bytes()).hexdigest()}
(staging/'verification_add_demo.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
print(json.dumps(report,indent=2))

