/**
 * Optional receiver template. Deploy/configure later; this file does not contact Google by itself.
 * Script properties: STOCK_NOTIFY_SECRET (32+ chars), STOCK_NOTIFY_SHEET_ID, STOCK_NOTIFY_TAB.
 * Use a dedicated tab. No notification sends or automatic retention are implemented here.
 */
function doPost(e) {
    function reply(data) {
        return ContentService.createTextOutput(JSON.stringify(data)).setMimeType(ContentService.MimeType.JSON);
    }
    var lock = null;
    try {
        if (!e || !e.postData || e.postData.contents.length > 16384) return reply({ok: false, error: 'invalid_request'});
        var data = JSON.parse(e.postData.contents);
        var props = PropertiesService.getScriptProperties();
        var secret = props.getProperty('STOCK_NOTIFY_SECRET');
        var sheetId = props.getProperty('STOCK_NOTIFY_SHEET_ID');
        var tab = props.getProperty('STOCK_NOTIFY_TAB');
        if (!secret || secret.length < 32 || !sheetId || !tab || data.secret !== secret) return reply({ok: false, error: 'unauthorized'});
        if (data.spreadsheet_id !== sheetId || data.tab !== tab) return reply({ok: false, error: 'wrong_destination'});
        if (data.version !== 1 || ['stock_notify.subscribed', 'stock_notify.backup'].indexOf(data.event) < 0 || data.consent !== true
            || !/^[a-f0-9]{64}$/.test(data.subscription_key) || !Number.isInteger(data.product_id) || data.product_id < 1
            || ['email', 'phone'].indexOf(data.channel) < 0 || typeof data.contact !== 'string' || !data.contact || data.contact.length > 190) {
            return reply({ok: false, error: 'invalid_payload'});
        }
        var backup = data.event === 'stock_notify.backup';
        if (backup && (!Number.isInteger(data.backup_revision) || data.backup_revision < 1 || !Number.isInteger(data.local_id) || data.local_id < 1 || ['waiting','ready','sent','failed'].indexOf(data.local_state) < 0)) return reply({ok: false, error: 'invalid_backup'});
        lock = LockService.getScriptLock();
        if (!lock.tryLock(20000)) return reply({ok: false, error: 'busy'});
        var sheet = SpreadsheetApp.openById(sheetId).getSheetByName(tab);
        if (!sheet) return reply({ok: false, error: 'missing_tab'});
        var headers = ['subscription_key', 'registered_at', 'product_id', 'product_name', 'product_url', 'channel', 'contact', 'state', 'consent', 'source_url', 'source_type', 'local_id', 'expires_at', 'backup_revision', 'backup_generation', 'updated_at', 'local_attempts'];
        var last = sheet.getLastRow();
        if (last === 0) {
            sheet.getRange(1, 1, 1, headers.length).setValues([headers]);
            last = 1;
        } else {
            var existingHeaders = sheet.getRange(1, 1, 1, headers.length).getValues()[0];
            var legacy = JSON.stringify(existingHeaders.slice(0, 10)) === JSON.stringify(headers.slice(0, 10))
                && existingHeaders.slice(10).every(function (value) { return !value; });
            if (JSON.stringify(existingHeaders) !== JSON.stringify(headers) && !legacy) return reply({ok: false, error: 'header_mismatch'});
            if (legacy) sheet.getRange(1, 1, 1, headers.length).setValues([headers]);
        }
        var found = last > 1 ? sheet.getRange(2, 1, last - 1, 1).createTextFinder(data.subscription_key).matchEntireCell(true).findNext() : null;
        var row = found ? found.getRow() : last + 1;
        // A delayed older request must not replace a newer snapshot of the same local row/run.
        if (backup && found) {
            var previous = sheet.getRange(row, 1, 1, headers.length).getValues()[0];
            if (previous[10] === 'database_backup' && String(previous[11]) === String(data.local_id)
                && String(previous[14] || '') === String(data.backup_generation || '') && Number(previous[13]) > data.backup_revision) {
                return reply({ok: true, spreadsheet_id: sheetId, tab: tab, subscription_key: data.subscription_key, backup_revision: data.backup_revision});
            }
        }
        var values = [data.subscription_key, data.registered_at, data.product_id, data.product_name, data.product_url, data.channel, data.contact, backup ? data.local_state : 'waiting', 'true', data.source_url, backup ? 'database_backup' : 'sheets', backup ? data.local_id : '', backup ? data.expires_at : '', backup ? data.backup_revision : '', backup ? (data.backup_generation || '') : '', backup ? data.updated_at : '', backup ? data.local_attempts : ''];
        // Plain text preserves phone zeros and prevents spreadsheet formula injection.
        values = values.map(function (value) {
            var text = String(value === undefined ? '' : value);
            return /^[=+@\-\t\r\n]/.test(text) ? "'" + text : text;
        });
        sheet.getRange(row, 1, 1, headers.length).setNumberFormat('@').setValues([values]);
        SpreadsheetApp.flush();
        return reply({ok: true, spreadsheet_id: sheetId, tab: tab, subscription_key: data.subscription_key, backup_revision: backup ? data.backup_revision : 0});
    } catch (error) {
        return reply({ok: false, error: 'write_failed'});
    } finally {
        if (lock && lock.hasLock()) lock.releaseLock();
    }
}
