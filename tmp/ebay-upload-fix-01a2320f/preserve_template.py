from pathlib import Path
import copy, hashlib, json, re, zipfile
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

source = Path(r"F:\www\darkscrub\outputs\01a2320f-c7c0-75c2-bcd1-77a1d2224bdc\G_Test00001_upload_test.xlsx")
staging = Path(r"F:\www\darkscrub\tmp\ebay-upload-fix-01a2320f")
output = source.with_name("G_Test00001_upload_test_SK.xlsx")
ns = {"s": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
rns = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
sha_before = hashlib.sha256(source.read_bytes()).hexdigest()

def sheet_path(z):
    wb = ET.fromstring(z.read("xl/workbook.xml"))
    sh = next(x for x in wb.find("s:sheets", ns) if x.attrib["name"] == "Listings")
    rid = sh.attrib["{" + rns + "}id"]
    rels = ET.fromstring(z.read("xl/_rels/workbook.xml.rels"))
    target = next(x.attrib["Target"] for x in rels if x.attrib["Id"] == rid)
    return target.lstrip("/") if target.startswith("/") else "xl/" + target

def value(z, node):
    if node is None:
        return None
    if node.attrib.get("t") == "s":
        strings = ET.fromstring(z.read("xl/sharedStrings.xml"))
        return "".join(strings[int(node.find("s:v", ns).text)].itertext())
    if node.attrib.get("t") == "inlineStr":
        return "".join(node.find("s:is", ns).itertext())
    v = node.find("s:v", ns)
    return v.text if v is not None else None

pattern = rb'<c\b(?=[^>]*\br="A4")[^>]*(?:/>|>.*?</c>)'
with zipfile.ZipFile(source) as original, zipfile.ZipFile(staging / "authored_country.xlsx") as authored:
    target = sheet_path(original)
    old_xml = original.read(target)
    root = ET.fromstring(old_xml)
    old_cell = root.find(".//s:c[@r='A4']", ns)
    old_text = value(original, old_cell)
    authored_root = ET.fromstring(authored.read(sheet_path(authored)))
    new_text = value(authored, authored_root.find(".//s:c[@r='A4']", ns))
    assert old_text == "*Action(SiteID=eBayMotors|Country=US|Currency=USD|Version=1193)"
    assert new_text == old_text.replace("|Country=US|", "|Country=SK|")
    assert value(original, root.find(".//s:c[@r='W5']", ns)) == "Trencin SK"
    matches = list(re.finditer(pattern, old_xml, re.S))
    assert len(matches) == 1
    old_raw = matches[0].group()
    attrs = re.search(rb"<c\b([^>]*)>", old_raw).group(1)
    attrs = re.sub(rb'\s+t="[^"]*"', b"", attrs)
    new_raw = b"<c" + attrs + b' t="inlineStr"><is><t>' + escape(new_text).encode("utf-8") + b"</t></is></c>"
    new_xml = re.sub(pattern, lambda _: new_raw, old_xml, count=1, flags=re.S)
    assert re.sub(pattern, b"", old_xml, flags=re.S) == re.sub(pattern, b"", new_xml, flags=re.S)
    assert not output.exists(), "Refusing to overwrite an existing output"
    with zipfile.ZipFile(output, "w") as final:
        final.comment = original.comment
        for info in original.infolist():
            final.writestr(copy.copy(info), new_xml if info.filename == target else original.read(info.filename))
    with zipfile.ZipFile(output) as final:
        assert final.testzip() is None
        assert original.namelist() == final.namelist()
        assert [x for x in original.namelist() if original.read(x) != final.read(x)] == [target]
        saved = ET.fromstring(final.read(target))
        get = lambda addr: saved.find(".//s:c[@r='" + addr + "']", ns)
        assert value(final, get("A4")) == new_text
        assert get("K5").attrib.get("t", "n") == "n" and value(final, get("K5")) == "159.99"
        assert get("R5") is None and get("F5") is None
        assert value(final, get("P5")) == "FixedPrice" and value(final, get("Q5")) == "GTC"
        assert value(final, get("AJ5")) == value(original, root.find(".//s:c[@r='AJ5']", ns))
        for name in final.namelist():
            if name.endswith((".xml", ".rels")):
                ET.fromstring(final.read(name))
assert hashlib.sha256(source.read_bytes()).hexdigest() == sha_before
report = {"output": str(output), "source_unchanged": True, "changed_cells": ["Listings!A4"], "country": "SK",
          "site": "eBayMotors", "currency": "USD", "earlier_fixes_preserved": True,
          "return_profile_unchanged": True, "all_other_xml_identical": True, "zip_valid": True, "xml_valid": True,
          "sha256": hashlib.sha256(output.read_bytes()).hexdigest()}
(staging / "verification_country.json").write_text(json.dumps(report, indent=2), encoding="utf-8")
print(json.dumps(report, indent=2))

