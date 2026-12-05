import test from 'node:test';
import assert from 'node:assert/strict';
import { pdfOperationId, validPdfInfo, normalizePage, searchDocument, resumeDocument, rememberDocument } from '../../resources/js/lib/documentPreview.ts';
const origin='https://roxifile.example';
const path='/files/4/download';
const checksum='a'.repeat(64), info={pages:10,checksum};
test('advanced viewer only accepts the current same-origin prepared PDF download operation',()=>{
    assert.equal(pdfOperationId(path+'?operation_id=45&inline=1',path,origin),45);
    for(const url of [
        '/files/5/download?operation_id=45','https://other.example/files/4/download?operation_id=45',
        'blob:https://roxifile.example/uuid','https://user@roxifile.example/files/4/download?operation_id=45',
        path+'?operation_id=0',path+'?operation_id=4&operation_id=5',path+'?operation_id=4.5',
        path+'?operation_id=99999999999999999999999999999',path,
    ])assert.equal(pdfOperationId(url,path,origin),null);
});
test('page metadata and direct page input fail closed',()=>{
    assert.ok(validPdfInfo(info));
    for(const value of [null,{}, {pages:0,checksum},{pages:101,checksum},{pages:3.5,checksum},{pages:'10',checksum},{pages:10,checksum:'wrong'}])assert.ok(!validPdfInfo(value));
    assert.equal(normalizePage(' 4 ',10),4);assert.equal(normalizePage(10,10),10);
    for(const value of [0,11,1.5,'1e1','4.0','',undefined])assert.equal(normalizePage(value,10),null);
});
test('search is Unicode-normalized, case-insensitive, page-local and bounded',()=>{
    assert.deepEqual(searchDocument(['Research research','notes','سلام پژوهش','e\u0301'],'RESEARCH'),[{page:1,matches:2}]);
    assert.deepEqual(searchDocument(['Research','سلام پژوهش'],'پژوهش'),[{page:2,matches:1}]);
    assert.deepEqual(searchDocument(['e\u0301'],'é'),[{page:1,matches:1}]);
    assert.deepEqual(searchDocument(['abc'],'  '),[]);
    assert.deepEqual(searchDocument(['a'.repeat(2000)],'a'),[{page:1,matches:1000}]);
});
test('resume remembers a verified page per account and exact file checksum, with 100-entry cap and clear',()=>{
    const values=new Map();
    const storage={getItem:key=>values.get(key)??null,setItem:(key,value)=>values.set(key,value)};
    assert.equal(resumeDocument(storage,1,7,info),1);
    rememberDocument(storage,1,7,info,8);
    assert.equal(resumeDocument(storage,1,7,info),8);
    assert.equal(resumeDocument(storage,2,7,info),1);
    assert.equal(resumeDocument(storage,1,8,info),1);
    assert.equal(resumeDocument(storage,1,7,{...info,checksum:'b'.repeat(64)}),1);
    assert.equal(resumeDocument(storage,1,7,{...info,pages:5}),1);
    rememberDocument(storage,1,7,info,null);
    assert.equal(resumeDocument(storage,1,7,info),1);
    for(let id=1;id<=110;id++)rememberDocument(storage,1,id,info,2);
    assert.equal(JSON.parse(values.get('roxifile.pdf.resume.v1.1')).length,100);
    assert.equal(resumeDocument(storage,1,1,info),1);
    assert.equal(resumeDocument(storage,1,110,info),2);
    values.set('roxifile.pdf.resume.v1.1','bad JSON');
    assert.equal(resumeDocument(storage,1,110,info),1);
    assert.doesNotThrow(()=>rememberDocument({getItem(){throw Error('disabled')},setItem(){}},1,1,info,2));
});
