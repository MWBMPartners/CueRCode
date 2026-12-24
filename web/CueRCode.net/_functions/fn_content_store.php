<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - What codes contain, kept encrypted (#225)
 * ==============================================================================
 *
 * Path: _functions/fn_content_store.php
 *
 * WHAT IT DOES (plain English):
 *   This is the ONE place that encrypts or decrypts what a code contains
 *   (decisions 0106 and 0111). There are two forms of stored code, and both
 *   are read correctly:
 *     - OLD (plain): the content is in tblQRCodes.qrPayload, the style in
 *       qrOptions, and the picture file is the picture itself.
 *     - NEW (sealed): content and style are one encrypted bundle in
 *       tblQRCodes.contentSealed (qrPayload is empty and qrOptions is "{}"),
 *       and the picture file, named "<uuid>.<8 characters>.<ext>.sealed",
 *       holds the picture encrypted.
 *
 * THE KEY (decision 0111): contents have their OWN keys, never ENCRYPTION_KEY,
 * from one line of auth_creds.php:
 *     define('CUERCODE_CONTENT_KEYS', ['main' => '<64 hex characters>']);
 * The first entry is the one new writes use; every entry can read. Each entry
 * must be NAMED (a list with no names, or with a number for a name, is refused).
 *
 * NEVER FALL BACK TO PLAIN, AND UNREADABLE IS NOT EMPTY: something that cannot
 * be opened (no key, wrong key, damaged, or moved from another code) throws
 * ContentStoreException, so no caller can mistake it for an empty code.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#225)
 * @see         fn_encryption.php - encryptValue(), decryptValue()
 * @see         _includes/sql/migrations/0047_code_contents_and_keeping_time.php
 * @see         fn_content_reseal.php - the job that encrypts older codes and moves them to a new key
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_encryption.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
// 🔗 Decision 0132: link addresses are encrypted with the same keys, so a key
//    counts as "in use" while any of them needs it.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';

/**
 * 🚨 Stored contents that cannot be opened (or sealed). Its message never
 *    holds any content or key.
 */
class ContentStoreException extends \RuntimeException
{
    /** 🏷️ The key name the unreadable value asked for ('' when it names none). */
    public string $keyName = '';
}

/** 🧪 The text a key's check phrase holds, followed by the key's name. */
const CUERCODE_CONTENT_KEY_CHECK_PHRASE = 'CueRCode content key check:';

/** 🗝️ Said with every message about a missing or wrong key, so nobody throws away the only key that opens something. */
const CUERCODE_CONTENT_KEEP_KEYS = 'Never delete or overwrite a key without keeping a safe copy of the old one: whatever was encrypted with a lost key can never be read again.';

/** 🏷️ The first line of a sealed picture's decrypted text. */
const CUERCODE_SEALED_PICTURE_MARK = 'CUERCODE-PICTURE-1';

/** 🎨 How a sealed dynamic-code style begins: "cs1:<key name>:<encrypted>" (decision 0113). A plain style is JSON, so it never starts like this. */
const CUERCODE_SEALED_STYLE_PREFIX = 'cs1:';

/** 🏷️ The first line of a sealed style's decrypted text. */
const CUERCODE_SEALED_STYLE_MARK = 'CUERCODE-STYLE-1';

/** 📄 The ending of a sealed picture's file name. */
const CUERCODE_SEALED_PICTURE_SUFFIX = '.sealed';

/**
 * 🎚️ The Global Admin switch "every copy of the site is ready": while it is on,
 *    new and redrawn codes are stored encrypted. Off (or no row) by default,
 *    and shared by every copy (a test site cannot change it). It exists
 *    because a copy still running an older program would send out an encrypted
 *    file as the picture, redraw an empty code over it and not clear it when
 *    an account is erased.
 */
const CUERCODE_SETTING_CONTENT_ENCRYPT = 'content_encryption_every_copy_ready';

/** 🗣️ What a caller is told when a code was made but could not be kept safely. */
const CUERCODE_CONTENT_NOT_KEPT_NOTE = 'This code was made but not saved, because the server cannot store it safely just now. Download it now: it cannot be fetched again later.';

// ==============================================================================
// 🧱 Upgrade 0047
// ==============================================================================

/**
 * 🧱 Has upgrade 0047 added the two content columns to tblQRCodes?
 *
 * If the question itself cannot be answered the columns are assumed to be
 * there: the query that follows then fails and nothing is given out, rather
 * than a sealed record being read as an empty one. (Not remembered, so it is
 * asked again next time.)
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function contentStoreReady(bool $forget = false): bool
{
    static $ready = null;

    if ($forget) {
        $ready = null;
        return false;
    }

    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN (?, ?)',
            'sss',
            ['tblQRCodes', 'contentSealed', 'contentKeyID']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    $ready = (is_array($row) && isset($row['found']) && (int) $row['found'] === 2);

    return $ready;
}

/**
 * 🧾 The extra columns a query must read so a sealed record can be opened.
 *    Empty before upgrade 0047.
 *
 * @param string $alias The tblQRCodes alias in the query (a fixed word in code)
 * @return string Ending with ", " when not empty
 */
function contentStoreSelectSql(string $alias): string
{
    if (!contentStoreReady()) {
        return '';
    }

    return '`' . $alias . '`.`contentSealed`, `' . $alias . '`.`contentKeyID`, ';
}

// ==============================================================================
// 🎚️ Should what is written now be encrypted?
// ==============================================================================

/**
 * 🎚️ The switch, read fresh from the database each time.
 *
 * Read directly, not through getConfig(), because getConfig() hands back its
 * default when the read fails, and "cannot tell" must never mean "store it
 * readable". The setting is shared by every copy, so tblSettings is the row
 * that applies.
 *
 * @return bool|null True: encrypt. False: store as before. Null: it could not
 *                   be read, so keep nothing.
 */
function contentStoreEncryptNew(): ?bool
{
    // 📌 With no database functions at all nothing can be stored either way.
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? LIMIT 1',
            's',
            [CUERCODE_SETTING_CONTENT_ENCRYPT]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return isset($row['settingValue']) && filter_var($row['settingValue'], FILTER_VALIDATE_BOOLEAN);
}

/**
 * ✍️ How a new record and its picture must be written now. Ask BEFORE opening
 *    a transaction (contentStoreKeyReady()).
 *
 *    'plain'  - the switch is off: as before.
 *    'sealed' - encrypted, with the key given.
 *    'none'   - the switch is on (or unreadable) and encrypting is not possible:
 *               NOTHING may be stored. The reason is logged here.
 *
 * @return array{mode: 'plain'|'sealed'|'none', name: string, key: string}
 */
function contentStorePrepareWrite(): array
{
    $answer = ['mode' => 'plain', 'name' => '', 'key' => ''];
    $switch = contentStoreEncryptNew();
    if ($switch === false) {
        return $answer;
    }

    $problem = 'the encryption switch could not be read';
    if ($switch === true) {
        $current = contentStoreCurrentKey();
        if (!contentStoreReady()) {
            $problem = 'database upgrade 0047 is not applied';
        } elseif ($current === null) {
            $problem = 'no usable content key is set in auth_creds.php';
        } elseif (!contentStoreKeyReady($current['name'], $current['key'])) {
            $problem = 'the content key is not shown to be the one the live copy recorded (see Code encryption in the admin menu)';
        } else {
            return ['mode' => 'sealed', 'name' => $current['name'], 'key' => $current['key']];
        }
    }

    if (function_exists('logError')) {
        logError('error', 'A code could not be stored safely, so it was not kept', $problem);
    }
    $answer['mode'] = 'none';

    return $answer;
}

/**
 * 🚦 Why this copy may not encrypt, or turn the switch on ('' when it may).
 *
 * @param string|null $copy   null = this copy
 * @param bool        $record True when the switch is being turned on: live then
 *                            also records the check phrase of its key, so that
 *                            every other copy is compared with it from the
 *                            start. In a caller's transaction the phrase is
 *                            stored, or undone, together with the switch.
 * @return string Plain words for the admin
 */
function contentStoreSwitchOnProblem(?string $copy = null, bool $record = false): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!contentStoreReady(false)) {
        return 'Database upgrade 0047 is not applied yet: apply it on the upgrades page first.';
    }
    $current = contentStoreCurrentKey();
    if ($current === null) {
        return 'This copy has no usable content key. Add CUERCODE_CONTENT_KEYS to auth_creds.php on every copy first (see the install notes). ' . CUERCODE_CONTENT_KEEP_KEYS;
    }

    // 🔑 The current key, and every key already used by something stored: this
    //    copy could not read what other copies wrote without them.
    try {
        $inUse = contentStoreKeyNamesInUse();
    } catch (\Throwable $e) {
        return 'Which content keys are already in use could not be read. Try again.';
    }
    $held = contentStoreKeys();
    foreach (array_unique(array_merge([$current['name']], $inUse)) as $name) {
        $shown = preg_replace('/[^A-Za-z0-9_-]/', '', $name);
        if (!isset($held[$name])) {
            return 'Stored codes use a content key named "' . $shown . '" that this copy does not hold. Add that key to auth_creds.php, beside the ones already there. ' . CUERCODE_CONTENT_KEEP_KEYS;
        }
        if (contentStoreKeyReady($name, $held[$name], ($record && $name === $current['name']), $copy)) {
            continue;
        }
        try {
            $state = contentStoreKeyState($name, $held[$name]);
        } catch (\Throwable $e) {
            return 'The content key "' . $shown . '" could not be checked just now. Try again.';
        }
        if ($state === 'same' || ($state === 'unchecked' && siteCopyRunsSharedJobs($copy))) {
            return 'The content key "' . $shown . '" could not be checked just now. Try again.';
        }
        if ($state === 'unchecked') {
            return 'The live copy has not recorded its content key "' . $shown . '" yet, so this copy cannot show that it holds the same one. It is compared by itself once the live copy\'s every-minute job has run.';
        }

        return 'The content key "' . $shown . '" on this copy does not match the one already in use under that name. Every copy needs the same key under the same name: correct the copy that is wrong. '
            . 'If the matching key is lost and nothing was encrypted with it, use a new name for the new key. ' . CUERCODE_CONTENT_KEEP_KEYS;
    }

    return '';
}

/**
 * 🧱 Has tblQRRedirects the style column (upgrade 0015)? A failed question
 *    throws, so no caller takes "cannot tell" for "no styles".
 *
 * @return bool
 */
function contentStoreStyleColumnReady(): bool
{
    $stmt = dbQuery(
        'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
        . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
        'ss',
        ['tblQRRedirects', 'styleJSON']
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) && (int) $row['found'] === 1;
}

/**
 * 🔑 The names of every content key that something in the database was
 *    encrypted with: code records and dynamic-code styles. Throws when it
 *    cannot be read.
 *
 * @return array<int, string>
 */
function contentStoreKeyNamesInUse(): array
{
    $names = [];
    if (contentStoreReady()) {
        $stmt = dbQuery('SELECT DISTINCT `contentKeyID` AS `keyName` FROM `tblQRCodes` WHERE `contentKeyID` IS NOT NULL');
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $names[(string) $row['keyName']] = true;
        }
        $stmt->close();
    }
    if (contentStoreStyleColumnReady()) {
        $stmt = dbQuery(
            "SELECT DISTINCT SUBSTRING_INDEX(SUBSTRING(`styleJSON`, 5), ':', 1) AS `keyName` "
            . 'FROM `tblQRRedirects` /* any kind of link */ WHERE `styleJSON` LIKE ?',
            's',
            [CUERCODE_SEALED_STYLE_PREFIX . '%']
        );
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $names[(string) $row['keyName']] = true;
        }
        $stmt->close();
    }
    // 🔗 Decision 0132: the addresses links lead to (upgrade 0065).
    if (linkAddressReady()) {
        $stmt = dbQuery('SELECT DISTINCT `contentKeyID` AS `keyName` FROM `tblLinkAddresses` WHERE `contentKeyID` IS NOT NULL');
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $names[(string) $row['keyName']] = true;
        }
        $stmt->close();
    }

    return array_map('strval', array_keys($names));
}

// ==============================================================================
// 🔑 Keys
// ==============================================================================

/**
 * 📋 The list as written in auth_creds.php (or the one a caller passes).
 *
 * @param array<mixed>|null $list A list to use instead of the constant
 * @return array<mixed>
 */
function contentStoreKeyList(#[\SensitiveParameter] ?array $list = null): array
{
    if ($list !== null) {
        return $list;
    }
    if (defined('CUERCODE_CONTENT_KEYS') && is_array(constant('CUERCODE_CONTENT_KEYS'))) {
        return constant('CUERCODE_CONTENT_KEYS');
    }

    return [];
}

/**
 * 🔑 The usable keys, name => key, in the order written. A name is up to 32
 *    letters, digits, "-" or "_", and not just a number; a key is 64 hex
 *    characters ("openssl rand -hex 32") and is never ENCRYPTION_KEY in any
 *    mix of capitals (decision 0111). Anything else (such as the template's
 *    placeholder) is left out.
 *
 *    A number for a name is refused because PHP gives an entry with no name
 *    the number 0, 1 and so on: a list written without names would otherwise
 *    be used, and adding or removing an entry would silently rename the rest.
 *
 * @param array<mixed>|null $list A list to use instead of the constant
 * @return array<string, string>
 */
function contentStoreKeys(#[\SensitiveParameter] ?array $list = null): array
{
    $usable = [];
    foreach (contentStoreKeyList($list) as $name => $key) {
        if (!is_string($name)) {
            continue;
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $name) !== 1) {
            continue;
        }
        if (!is_string($key) || preg_match('/^[0-9a-fA-F]{64}$/D', $key) !== 1) {
            continue;
        }
        // 🔡 Hex means the same in capitals or not, so it is compared that way.
        if (defined('ENCRYPTION_KEY') && hash_equals(strtolower((string) constant('ENCRYPTION_KEY')), strtolower($key))) {
            continue;
        }
        $usable[$name] = $key;
    }

    return $usable;
}

/**
 * ✍️ The key new writes use: the FIRST entry of the list. If that entry is not
 *    usable there is none - a mistyped new key must not mean writing with an
 *    older one.
 *
 * @param array<mixed>|null $list A list to use instead of the constant
 * @return array{name: string, key: string}|null
 */
function contentStoreCurrentKey(#[\SensitiveParameter] ?array $list = null): ?array
{
    $all = contentStoreKeyList($list);
    if ($all === []) {
        return null;
    }
    $first  = array_key_first($all);
    $usable = contentStoreKeys($list);
    if (!is_string($first) || !isset($usable[$first])) {
        return null;
    }

    return ['name' => $first, 'key' => $usable[$first]];
}

/**
 * 🧪 Is this copy's key the one the live copy recorded under that name? A
 *    database problem throws.
 *
 * @param string $name  The key's name
 * @param string $key   The key
 * @param bool   $fresh True to read the phrase as it is now, even inside a
 *                      transaction that began earlier
 * @return string 'same'; 'other' (it is a different key, or opens nothing that
 *                is stored under the name); or 'unchecked' (live has recorded
 *                none yet, so nothing shows that it is the same)
 */
function contentStoreKeyState(string $name, #[\SensitiveParameter] string $key, bool $fresh = false): string
{
    $lock = '';
    if ($fresh) {
        $lock = ' LOCK IN SHARE MODE';
    }
    $stmt = dbQuery('SELECT `checkPhrase` FROM `tblContentKeys` WHERE `keyName` = ? LIMIT 1' . $lock, 's', [$name]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (is_array($row)) {
        try {
            $phrase = decryptValue((string) $row['checkPhrase'], $key);
        } catch (\Throwable $e) {
            return 'other';
        }
        if ($phrase === CUERCODE_CONTENT_KEY_CHECK_PHRASE . $name) {
            return 'same';
        }
        return 'other';
    }

    // 🚫 Records already use this name: this key must open them.
    if (!contentStoreKeyOpensStored($name, $key)) {
        return 'other';
    }

    return 'unchecked';
}

/**
 * 🧪 Before anything is written with a key: is it shown to be the right one?
 *    Every copy shares the database, so a copy holding a different key under
 *    the same name would write records the others cannot read.
 *
 *    Only the LIVE copy records the check phrase that the others are compared
 *    with, and only after showing that its key opens a record already stored
 *    under that name, when there is one (the phrase may have been lost, for
 *    example in a partly restored database). Any other copy may write only
 *    once its key opens the phrase live recorded. Were a test copy with a
 *    mistyped key to record it first, live would be locked out.
 *
 * ⚠️ Call this BEFORE opening a database transaction, not inside one: the
 *    stored phrase must not be undone by a rollback, and it must not hold
 *    other requests up until a transaction ends. (The one exception is turning
 *    the switch on: contentStoreSwitchOnProblem().)
 *
 * @param string      $name  The key's name
 * @param string      $key   The key
 * @param bool        $store False to check only, recording no phrase
 * @param string|null $copy  null = this copy
 * @return bool False when it cannot be shown to be the same key (write nothing)
 */
function contentStoreKeyReady(string $name, #[\SensitiveParameter] string $key, bool $store = true, ?string $copy = null): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $state = contentStoreKeyState($name, $key);
        if ($state !== 'unchecked') {
            return $state === 'same';
        }

        if ($copy === null) {
            $copy = siteCopyValuesCopy();
        }
        if (!siteCopyRunsSharedJobs($copy)) {
            return false;
        }
        if (!$store) {
            return true;
        }

        // 📌 IGNORE: another request may have stored it a moment ago; the
        //    phrase that is actually stored is read and checked below.
        $insert = dbQuery(
            'INSERT IGNORE INTO `tblContentKeys` (`keyName`, `checkPhrase`) VALUES (?, ?)',
            'ss',
            [$name, encryptValue(CUERCODE_CONTENT_KEY_CHECK_PHRASE . $name, $key)]
        );
        $insert->close();

        return contentStoreKeyState($name, $key, true) === 'same';
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * 🔎 Does this key open what is already stored under its name? True when
 *    nothing is stored under the name. The five oldest are tried and one that
 *    opens is enough, so a single damaged record does not stop all new writes.
 *    A failed read throws (the caller then writes nothing).
 *
 * @param string $name The key's name
 * @param string $key  The key
 * @return bool
 */
function contentStoreKeyOpensStored(string $name, #[\SensitiveParameter] string $key): bool
{
    if (!contentStoreReady()) {
        return true;
    }

    $stmt = dbQuery(
        'SELECT `qrID`, `contentSealed`, `contentKeyID` FROM `tblQRCodes` '
        . 'WHERE `contentKeyID` = ? AND `contentSealed` IS NOT NULL ORDER BY `qrID` ASC LIMIT 5',
        's',
        [$name]
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // 🎨 Dynamic-code styles sealed under the name count too (decision 0113).
    $styles = [];
    if (contentStoreStyleColumnReady()) {
        $stmt = dbQuery(
            'SELECT `redirectUUID`, `styleJSON` FROM `tblQRRedirects` /* any kind of link */ WHERE `styleJSON` LIKE ? ORDER BY `redirectID` ASC LIMIT 5',
            's',
            // 📌 "_" is a wildcard in LIKE and is allowed in a key name.
            [CUERCODE_SEALED_STYLE_PREFIX . str_replace('_', '\\_', $name) . ':%']
        );
        $styles = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    // 🔗 ...and a few link addresses (decision 0132).
    $addresses = [];
    if (linkAddressReady()) {
        $stmt = dbQuery('SELECT `addressRef`, `addressText` FROM `tblLinkAddresses` WHERE `contentKeyID` = ? ORDER BY `addressID` ASC LIMIT 5', 's', [$name]);
        $addresses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    if ($rows === [] && $styles === [] && $addresses === []) {
        return true;
    }
    foreach ($rows as $row) {
        try {
            contentStoreOpenRow($row, [$name => $key]);
            return true;
        } catch (ContentStoreException $e) {
            // 📌 The next one is tried.
            continue;
        }
    }
    foreach ($addresses as $address) {
        try {
            contentStoreOpenStyle((string) $address['addressText'], linkAddressBinding((string) $address['addressRef']), [$name => $key]);
            return true;
        } catch (ContentStoreException $e) {
            // 🔁 Damaged, or another key: try the next one.
            continue;
        }
    }
    foreach ($styles as $style) {
        try {
            contentStoreOpenStyle((string) $style['styleJSON'], (string) $style['redirectUUID'], [$name => $key]);
            return true;
        } catch (ContentStoreException $e) {
            // 📌 The next one is tried.
            continue;
        }
    }

    return false;
}

/**
 * 🔑 Is the key a sealed record names held by this copy AND shown to be the
 *    right one (its check phrase opens)? When it is, a record that still will
 *    not open is damaged on its own; when it is not, the fault is this copy's
 *    set-up and would affect every record under that name.
 *
 * @param array<string, mixed> $row A sealed tblQRCodes row
 * @return bool True also when the row names no key at all (it is damaged)
 */
function contentStoreRowKeyIsProven(array $row): bool
{
    if (!isset($row['contentKeyID']) || (string) $row['contentKeyID'] === '') {
        return true;
    }
    $name = (string) $row['contentKeyID'];
    $keys = contentStoreKeys();

    return isset($keys[$name]) && contentStoreKeyReady($name, $keys[$name]);
}

// ==============================================================================
// 🗄️ The record
// ==============================================================================

/**
 * ❓ Is this record in the sealed form? Either column being filled says yes, so
 *    a half-written or damaged record is never read as a plain (empty) one;
 *    contentStoreOpenRow() then refuses it.
 *
 * @param array<string, mixed> $row A tblQRCodes row
 * @return bool
 */
function contentStoreRowIsSealed(array $row): bool
{
    return isset($row['contentSealed']) || isset($row['contentKeyID']);
}

/**
 * 🔒 Content and style as one encrypted bundle, tied to its record's number.
 *    The content is base64 inside it, because JSON refuses some byte runs.
 *
 * @param int    $qrID        The record it belongs to
 * @param string $payload     What the code contains
 * @param string $optionsJson The style, as the JSON text qrOptions would hold
 *                            (anything that is not a JSON list or object is
 *                            refused, such as the false json_encode() returns)
 * @param string $key         The content key
 * @return string For tblQRCodes.contentSealed
 *
 * @throws ContentStoreException
 */
function contentStoreSealRow(
    int $qrID,
    #[\SensitiveParameter] string $payload,
    #[\SensitiveParameter] string $optionsJson,
    #[\SensitiveParameter] string $key
): string {
    if (!is_array(json_decode($optionsJson, true))) {
        throw new ContentStoreException('The style settings could not be prepared for encryption.');
    }

    $bundle = json_encode(
        ['v' => 1, 'qrID' => $qrID, 'payload' => base64_encode($payload), 'options' => $optionsJson],
        JSON_UNESCAPED_SLASHES
    );
    if ($bundle === false) {
        throw new ContentStoreException('The contents could not be prepared for encryption.');
    }

    try {
        return encryptValue($bundle, $key);
    } catch (\Throwable $e) {
        throw new ContentStoreException('The contents could not be encrypted.');
    }
}

/**
 * 🔓 A record with qrPayload and qrOptions filled in, whichever form it is
 *    stored in. An old (plain) record is returned unchanged.
 *
 * @param array<string, mixed>   $row  Needs qrID, and contentSealed and
 *                                     contentKeyID once upgrade 0047 is there
 * @param array<mixed>|null      $list Keys to use instead of the constant
 * @return array<string, mixed>
 *
 * @throws ContentStoreException When a sealed record cannot be opened
 */
function contentStoreOpenRow(array $row, #[\SensitiveParameter] ?array $list = null): array
{
    if (!contentStoreRowIsSealed($row)) {
        return $row;
    }

    // ⚖️ The two columns are written together: one without the other is damage.
    $name   = '';
    $sealed = '';
    if (isset($row['contentKeyID'])) {
        $name = (string) $row['contentKeyID'];
    }
    if (isset($row['contentSealed'])) {
        $sealed = (string) $row['contentSealed'];
    }
    if ($name === '' || $sealed === '') {
        throw new ContentStoreException('The stored record is incomplete.');
    }

    $keys = contentStoreKeys($list);
    if (!isset($keys[$name])) {
        throw new ContentStoreException('This copy of the site does not hold the key these contents need.');
    }

    try {
        $text = decryptValue($sealed, $keys[$name]);
    } catch (\Throwable $e) {
        throw new ContentStoreException('The stored contents could not be decrypted (wrong key, or damaged).');
    }

    $bundle = json_decode($text, true);
    if (!is_array($bundle) || !isset($bundle['v'], $bundle['qrID'], $bundle['payload'], $bundle['options'])
        || $bundle['v'] !== 1 || !is_string($bundle['payload']) || !is_string($bundle['options'])
    ) {
        throw new ContentStoreException('The stored contents are not in a form this site knows.');
    }
    // 🔀 A bundle copied onto another record is refused.
    if (!isset($row['qrID']) || $bundle['qrID'] !== (int) $row['qrID']) {
        throw new ContentStoreException('The stored contents belong to another record.');
    }
    $payload = base64_decode($bundle['payload'], true);
    if ($payload === false) {
        throw new ContentStoreException('The stored contents are damaged.');
    }

    $row['qrPayload'] = $payload;
    $row['qrOptions'] = $bundle['options'];

    return $row;
}

// ==============================================================================
// 🎨 A dynamic code's saved style (decision 0113)
// ==============================================================================

/**
 * 🔒 The style of a dynamic code (frame wording, uploaded logo and all) as the
 *    text kept in tblQRRedirects.styleJSON when it is encrypted. The code's
 *    redirectUUID is encrypted with it, so a value moved to another code is
 *    refused.
 *
 * @param string $styleText The plain style (JSON text)
 * @param string $uuid      The code's redirectUUID
 * @param string $keyName   The key's name
 * @param string $key       The key
 * @return string
 *
 * @throws ContentStoreException
 */
function contentStoreSealStyle(
    #[\SensitiveParameter] string $styleText,
    string $uuid,
    string $keyName,
    #[\SensitiveParameter] string $key
): string {
    try {
        $sealed = encryptValue(CUERCODE_SEALED_STYLE_MARK . "\n" . $uuid . "\n" . $styleText, $key);
    } catch (\Throwable $e) {
        throw new ContentStoreException('The style settings could not be encrypted.');
    }

    return CUERCODE_SEALED_STYLE_PREFIX . $keyName . ':' . $sealed;
}

/**
 * 🔓 The plain style from the stored value. A value stored before encryption
 *    was on is returned unchanged.
 *
 * @param string            $stored The stored value
 * @param string            $uuid   The redirectUUID of the code it was read from
 * @param array<mixed>|null $list   Keys to use instead of the constant
 * @return string
 *
 * @throws ContentStoreException When a sealed value cannot be opened
 */
function contentStoreOpenStyle(string $stored, string $uuid, #[\SensitiveParameter] ?array $list = null): string
{
    if (!str_starts_with($stored, CUERCODE_SEALED_STYLE_PREFIX)) {
        return $stored;
    }

    $parts = explode(':', $stored, 3);
    $name  = '';
    if (count($parts) === 3) {
        $name = $parts[1];
    }
    $refuse = static function (string $message) use ($name): ContentStoreException {
        $problem          = new ContentStoreException($message);
        $problem->keyName = $name;
        return $problem;
    };

    $keys = contentStoreKeys($list);
    if ($name === '' || !isset($keys[$name])) {
        throw $refuse('This copy of the site does not hold the key this saved style needs, or it is damaged.');
    }
    try {
        $text = decryptValue($parts[2], $keys[$name]);
    } catch (\Throwable $e) {
        throw $refuse('The saved style could not be decrypted (wrong key, or damaged).');
    }
    $inside = explode("\n", $text, 3);
    if (count($inside) !== 3 || $inside[0] !== CUERCODE_SEALED_STYLE_MARK || $inside[1] !== $uuid) {
        throw $refuse('The saved style belongs to another code.');
    }

    return $inside[2];
}

// ==============================================================================
// 🖼️ The picture file
// ==============================================================================

/**
 * ❓ Is this the file name of a sealed picture?
 *
 * @param string $path A stored or full path
 * @return bool
 */
function contentStorePictureIsSealed(string $path): bool
{
    return str_ends_with($path, CUERCODE_SEALED_PICTURE_SUFFIX);
}

/**
 * 🏷️ The name of the key a stored picture file was encrypted with, read from
 *    its first line without opening the rest.
 *
 * @param string $path The file's full path
 * @return string|null '' for a readable (plain) picture; null when it cannot be told
 */
function contentStorePictureFileKey(string $path): ?string
{
    if (!contentStorePictureIsSealed($path)) {
        return '';
    }
    $start = @file_get_contents($path, false, null, 0, 40);
    if ($start === false || preg_match('/^([A-Za-z0-9_-]{1,32})\n/', $start, $match) !== 1) {
        return null;
    }

    return $match[1];
}

/**
 * 🔒 The text of a sealed picture file: the key's name on the first line, then
 *    the encrypted picture. The code's uuid is encrypted with the picture, so
 *    a file moved to another code is refused.
 *
 * @param string $bytes   The picture
 * @param string $uuid    The code's qrUUID
 * @param string $keyName The key's name
 * @param string $key     The key
 * @return string
 *
 * @throws ContentStoreException
 */
function contentStoreSealPicture(
    #[\SensitiveParameter] string $bytes,
    string $uuid,
    string $keyName,
    #[\SensitiveParameter] string $key
): string {
    try {
        $sealed = encryptValue(CUERCODE_SEALED_PICTURE_MARK . "\n" . $uuid . "\n" . $bytes, $key);
    } catch (\Throwable $e) {
        throw new ContentStoreException('The picture could not be encrypted.');
    }

    return $keyName . "\n" . $sealed;
}

/**
 * 🔓 The picture inside a sealed file's text.
 *
 * @param string            $fileText The file's contents
 * @param string            $uuid     The qrUUID of the code asked for
 * @param array<mixed>|null $list     Keys to use instead of the constant
 * @return string The picture
 *
 * @throws ContentStoreException
 */
function contentStoreOpenPicture(string $fileText, string $uuid, #[\SensitiveParameter] ?array $list = null): string
{
    $parts = explode("\n", $fileText, 2);
    $keys  = contentStoreKeys($list);
    if (count($parts) !== 2 || !isset($keys[$parts[0]])) {
        throw new ContentStoreException('This copy of the site does not hold the key this picture needs, or the file is damaged.');
    }

    try {
        $text = decryptValue($parts[1], $keys[$parts[0]]);
    } catch (\Throwable $e) {
        throw new ContentStoreException('The stored picture could not be decrypted (wrong key, or damaged).');
    }

    $inside = explode("\n", $text, 3);
    if (count($inside) !== 3 || $inside[0] !== CUERCODE_SEALED_PICTURE_MARK || $inside[1] !== $uuid) {
        throw new ContentStoreException('The stored picture belongs to another code.');
    }

    return $inside[2];
}

/**
 * 📖 The picture in a file the caller has already found with uploadsResolve(),
 *    sealed or plain.
 *
 * @param string            $realPath The file's full path
 * @param string            $uuid     The code's qrUUID
 * @param array<mixed>|null $list     Keys to use instead of the constant
 * @return string The picture
 *
 * @throws ContentStoreException
 */
function contentStoreReadPicture(string $realPath, string $uuid, #[\SensitiveParameter] ?array $list = null): string
{
    $text = @file_get_contents($realPath);
    if ($text === false) {
        throw new ContentStoreException('The stored picture could not be read.');
    }
    if (!contentStorePictureIsSealed($realPath)) {
        return $text;
    }

    return contentStoreOpenPicture($text, $uuid, $list);
}

/**
 * 💾 Write a picture sealed, ALWAYS as a new file
 *    ("qrcodes/<uuid>.<8 random characters>.<ext>.sealed"): the caller then
 *    switches the record to it only if the record still points at the old
 *    file, so two writers cannot overwrite each other.
 *
 * @param string $bytes   The picture
 * @param string $uuid    The code's qrUUID
 * @param string $ext     png, jpg, jpeg, gif, webp, svg or pdf
 * @param string $keyName The key's name
 * @param string $key     The key
 * @return string|null The file's full path, or null when nothing was kept
 */
function contentStoreWritePicture(
    #[\SensitiveParameter] string $bytes,
    string $uuid,
    string $ext,
    string $keyName,
    #[\SensitiveParameter] string $key
): ?string {
    if (preg_match('/^[0-9a-fA-F-]{36}$/D', $uuid) !== 1
        || !in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'pdf'], true)
    ) {
        return null;
    }

    $folder = uploadsFolder('qrcodes');
    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
        return null;
    }

    try {
        $text = contentStoreSealPicture($bytes, $uuid, $keyName, $key);
    } catch (ContentStoreException $e) {
        return null;
    }

    $path   = $folder . $uuid . '.' . bin2hex(random_bytes(4)) . '.' . $ext . CUERCODE_SEALED_PICTURE_SUFFIX;
    $handle = @fopen($path, 'xb');
    if ($handle === false) {
        return null;
    }
    $written = fwrite($handle, $text);
    // 💽 On the disk before anyone removes the file it replaces, so a power
    //    cut cannot leave the code with neither.
    $synced  = fflush($handle) && fsync($handle);
    $closed  = fclose($handle);
    if ($written !== strlen($text) || !$synced || !$closed) {
        @unlink($path);
        return null;
    }
    @chmod($path, 0644);

    return $path;
}
