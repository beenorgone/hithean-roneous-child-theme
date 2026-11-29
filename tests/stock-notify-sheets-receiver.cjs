/** Receiver regression: authenticate, preserve other tabs, deduplicate under lock, escape formulas and acknowledge only writes. */
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const rows = [];
let locked = false, flushes = 0, opens = 0, fail = false;
const props = {STOCK_NOTIFY_SECRET:'s'.repeat(32), STOCK_NOTIFY_SHEET_ID:'abcdefghijklmnopqrstuv', STOCK_NOTIFY_TAB:'Báo hàng'};
const sheet = {
    getLastRow:()=>rows.length,
    getRange(row, col, height, width) {
        return {
            setNumberFormat(){return this;},
            setValues(values){if(fail)throw Error('write'); values.forEach((v,i)=>rows[row-1+i]=Array.from(v));return this;},
            getValues(){return rows.slice(row-1,row-1+height).map(r=>r.slice(col-1,col-1+width));},
            createTextFinder(key){return {matchEntireCell(){return this;},findNext(){const index=rows.findIndex((r,i)=>i>0&&r[0]===key);return index<0?null:{getRow:()=>index+1};}};}
        };
    }
};
const context = {
    ContentService:{MimeType:{JSON:'json'},createTextOutput:text=>({setMimeType:()=>JSON.parse(text)})},
    PropertiesService:{getScriptProperties:()=>({getProperty:key=>props[key]})},
    LockService:{getScriptLock:()=>({tryLock:()=>{locked=true;return true;},hasLock:()=>locked,releaseLock:()=>{locked=false;}})},
    SpreadsheetApp:{openById:id=>{opens++;assert.equal(id,props.STOCK_NOTIFY_SHEET_ID);return {getSheetByName:name=>name===props.STOCK_NOTIFY_TAB?sheet:null};},flush:()=>{flushes++;}}
};
vm.createContext(context);
vm.runInContext(fs.readFileSync('tools/stock-notify-google-sheets.gs','utf8'), context);
const payload = {version:1,event:'stock_notify.subscribed',consent:true,secret:props.STOCK_NOTIFY_SECRET,spreadsheet_id:props.STOCK_NOTIFY_SHEET_ID,tab:props.STOCK_NOTIFY_TAB,subscription_key:'a'.repeat(64),product_id:7,product_name:'=IMPORTXML("evil")',product_url:'https://example.test/product/7',channel:'phone',contact:'0912345678',registered_at:'2026-11-29T00:00:00Z',source_url:'https://example.test/'};
const send = data=>context.doPost({postData:{contents:JSON.stringify(data)}});
assert.equal(send({...payload,secret:'wrong'}).ok,false);assert.equal(opens,0);
assert.equal(send({...payload,tab:'Other'}).ok,false);assert.equal(opens,0);
assert.equal(send(payload).ok,true);assert.equal(rows.length,2);assert.equal(locked,false);assert.equal(flushes,1);
assert.equal(rows[1][6],'0912345678');assert(rows[1][3].startsWith("'="));
assert.equal(send(payload).ok,true);assert.equal(rows.length,2,'Retries upsert the same row');
rows[0][0]='Unrelated header';assert.equal(send(payload).ok,false);assert.equal(rows.length,2);rows[0][0]='subscription_key';
const backup = {...payload,event:'stock_notify.backup',local_id:1,local_state:'sent',backup_revision:3,backup_generation:'run-one',expires_at:'2027-05-01 00:00:00',updated_at:'2026-11-29 00:00:00',local_attempts:1};
assert.equal(send(backup).backup_revision,3);assert.equal(rows[1][7],'sent');assert.equal(rows[1][10],'database_backup');
assert.equal(send({...backup,backup_revision:2,local_state:'waiting'}).ok,true);assert.equal(rows[1][7],'sent','Delayed snapshots cannot replace newer state');
assert.equal(send({...backup,backup_revision:1,backup_generation:'run-two',local_state:'waiting'}).ok,true);assert.equal(rows[1][7],'waiting','Explicit new backup generation can refresh restored local data');
rows[0]=rows[0].slice(0,10);rows[1]=rows[1].slice(0,10);
assert.equal(send(backup).ok,true);assert.equal(rows[0].length,17,'Upgrade legacy headers without replacing contact rows');assert.equal(rows.length,2);
fail=true;assert.equal(send(payload).ok,false);assert.equal(locked,false);
console.log('PASS: Google Sheets receiver authentication, deduplication, formula escaping and durable receipts');
