<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - The addresses that links lead to: kind of link, and encryption
 * ==============================================================================
 *
 * Path: _functions/fn_link_address.php
 *
 * WHAT IT DOES (plain English):
 *   1. KIND OF LINK. tblQRRedirects holds two kinds since upgrade 0065:
 *      "editable" (a member's dynamic code) and "automatic" (the short link of
 *      an ordinary web-link code, decision 0127). EVERY query on that table
 *      says which it means: linkKindSql('editable') or linkKindSql('automatic')
 *      in its WHERE, or the comment "any kind of link" after the table's name.
 *      tests/test_link_kinds.php fails on a query that says neither.
 *   2. ENCRYPTED ADDRESSES (decision 0132). While code encryption is on, an
 *      address is written, encrypted, to tblLinkAddresses, and the column that
 *      used to hold it holds a short reference ("la1:" and an identifier).
 *      That covers the current and previous address, what a comparison found,
 *      the check queue, the review flags, the list of harmful addresses and the
 *      activity log, for both kinds of link. While encryption is off, and
 *      before upgrade 0065, everything stays in its old column as before.
 *
 * HOW TO USE IT:
 *   - Writing: put linkAddressStore($address, ...) in the column. It answers
 *     the address itself or a reference, and throws when it can do neither
 *     safely. NEVER write an address to a column any other way.
 *   - Reading: pass the row(s) through linkAddressOpenRows() straight after
 *     the query. After that the columns hold the plain address, as before.
 *   - Comparing in SQL: read the stored value first, compare the opened one in
 *     PHP, then use the STORED value in the WHERE (dynamicQrNoteSafety()).
 *   - Blanking a column: blank it as before, then call
 *     linkAddressForgetUnused(), which empties what nothing refers to any more.
 *
 * WHY A REFERENCE: an encrypted address is longer than the address, so it does
 * not fit the old columns, and an upgrade may only add things (decision 0074).
 * One table also means one place to move to a new key.
 *
 * KEEP RECORDS (decision 0119 and the standing rule): a row here is never
 * removed. When its address must go, addressText is emptied and emptiedAt says
 * when.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (web-link short links, stage 1)
 * @see         _includes/sql/migrations/0065_web_links.php
 * @see         docs/decisions/0132-destination-address-encrypted-before-short-links-go-live.md
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

// 🔖 What a column holds instead of an address: this, and an identifier.
//    No web address can start with it.
if (!defined('CUERCODE_LINK_ADDRESS_PREFIX')) {
    define('CUERCODE_LINK_ADDRESS_PREFIX', 'la1:');
}

// 🧾 How many opened addresses are remembered while one page is answered.
if (!defined('CUERCODE_LINK_ADDRESS_REMEMBER')) {
    define('CUERCODE_LINK_ADDRESS_REMEMBER', 500);
}

// ==============================================================================
// 🏷️ Which kind of link
// ==============================================================================

/**
 * 🔎 Has upgrade 0065 been applied? The table is its last step, so when that
 *    is there, everything is. Remembered only once the answer is yes. When the
 *    question cannot be asked the answer is yes: a query then fails on a
 *    missing column, instead of quietly mixing two kinds of link.
 *
 * @param bool $forget Forget what is remembered (tests)
 * @return bool
 */
function linkAddressReady(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
        return false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?',
            's',
            ['tblLinkAddresses']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    $ready = (is_array($row) && isset($row['found']) && (int) $row['found'] === 1);

    return $ready;
}

/**
 * 🏷️ The WHERE condition for one kind of link in tblQRRedirects. Before
 *    upgrade 0065 every link is editable.
 *
 * @param string $kind  'editable' or 'automatic'
 * @param string $alias The table's alias in the query ('' = none)
 * @return string
 */
function linkKindSql(string $kind, string $alias = ''): string
{
    if (!in_array($kind, ['editable', 'automatic'], true)) {
        throw new \InvalidArgumentException('Unknown kind of link.');
    }
    if (!linkAddressReady()) {
        if ($kind === 'editable') {
            return '1 = 1';
        }
        return '1 = 0';
    }

    $prefix = '';
    if ($alias !== '') {
        $prefix = '`' . str_replace('`', '', $alias) . '`.';
    }

    return $prefix . "`linkKind` = '" . $kind . "'";
}

/**
 * 🏷️ The kind of link as a column to read.
 *
 * @param string $alias The table's alias in the query ('' = none)
 * @return string
 */
function linkKindColumnSql(string $alias = ''): string
{
    if (!linkAddressReady()) {
        return "'editable' AS `linkKind`, NULL AS `endedAt`, NULL AS `endedReason`";
    }

    $prefix = '';
    if ($alias !== '') {
        $prefix = '`' . str_replace('`', '', $alias) . '`.';
    }

    return $prefix . '`linkKind`, ' . $prefix . '`endedAt`, ' . $prefix . '`endedReason`';
}

/**
 * ❓ Is this row an automatic short link? PURE.
 *
 * @param array<string, mixed> $row
 * @return bool
 */
function linkRowIsAutomatic(array $row): bool
{
    return isset($row['linkKind']) && $row['linkKind'] === 'automatic';
}

/**
 * 🗣️ What this code is called in emails and on admin screens. PURE.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function linkRowWord(array $row): string
{
    if (linkRowIsAutomatic($row)) {
        return 'web-link code';
    }

    return 'dynamic code';
}

/**
 * 🗣️ The same for an email to the person who made it. PURE.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function linkRowOwnerWord(array $row): string
{
    return str_replace(' code', ' QR code', linkRowWord($row));
}

/**
 * 👤 Whose code this is, for our own team. A visitor's web-link code has no
 *    account, and must never be shown as "account 0". PURE.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function linkRowOwnerWords(array $row): string
{
    if (isset($row['ownerUserID'])) {
        return 'account ' . (int) $row['ownerUserID'];
    }

    return 'no account';
}

// ==============================================================================
// ✍️ Writing an address
// ==============================================================================

/**
 * ❓ Is this stored value a reference (and not an address)? PURE.
 *
 * @param mixed $stored
 * @return bool
 */
function linkAddressIsReference(mixed $stored): bool
{
    return is_string($stored)
        && preg_match('/^' . CUERCODE_LINK_ADDRESS_PREFIX . '[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $stored) === 1;
}

/**
 * 🔐 What an address is bound to when it is encrypted: its own reference, so
 *    a value copied to another row is refused. PURE.
 *
 * @param string $reference The identifier, without "la1:"
 * @return string
 */
function linkAddressBinding(string $reference): string
{
    return 'link-address:' . $reference;
}

/**
 * 🔐 Are addresses encrypted right now? 'sealed' (yes), 'plain' (encryption is
 *    off, or upgrade 0065 is not applied) or 'none' (it is on, but not
 *    possible at this moment: nothing may be stored).
 *
 * @return string
 */
function linkAddressMode(): string
{
    if (!linkAddressReady()) {
        return 'plain';
    }

    return (string) contentStorePrepareWrite()['mode'];
}

/**
 * ✍️ The value to put in a column for this address: a reference to its
 *    encrypted copy, or the address itself while encryption is off.
 *
 * @param string   $address
 * @param string   $purpose    'link', 'check', 'flag', 'hit', 'compare' or 'log'
 * @param int|null $redirectID The link it belongs to (null = none, or not made yet)
 * @param int|null $userID     Whose address it is (null = nobody signed in)
 * @return string
 *
 * @throws ContentStoreException When it should be encrypted and cannot be
 */
function linkAddressStore(#[\SensitiveParameter] string $address, string $purpose, ?int $redirectID, ?int $userID): string
{
    if ($address === '' || !linkAddressReady()) {
        return $address;
    }

    $write = contentStorePrepareWrite();
    if ($write['mode'] === 'plain') {
        return $address;
    }
    if ($write['mode'] !== 'sealed') {
        throw new ContentStoreException('The address could not be stored safely, so it was not stored.');
    }

    return linkAddressStoreSealed($address, $purpose, $redirectID, $userID, siteCopyValuesCopy(), (string) $write['name'], (string) $write['key']);
}

/**
 * 🔐 The encrypted copy itself. The caller has decided that it is wanted.
 *
 * @param string   $address
 * @param string   $purpose
 * @param int|null $redirectID
 * @param int|null $userID
 * @param string   $copy       The copy of the site that writes it
 * @param string   $keyName
 * @param string   $key
 * @return string The reference
 *
 * @throws ContentStoreException
 */
function linkAddressStoreSealed(
    #[\SensitiveParameter] string $address,
    string $purpose,
    ?int $redirectID,
    ?int $userID,
    string $copy,
    string $keyName,
    #[\SensitiveParameter] string $key
): string {
    if (!function_exists('generateUUIDv4')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    }
    $reference = strtolower(generateUUIDv4());
    try {
        $sealed = contentStoreSealStyle($address, linkAddressBinding($reference), $keyName, $key);
        $stmt   = dbQuery(
            'INSERT INTO `tblLinkAddresses` (`addressRef`, `addressText`, `contentKeyID`, `redirectID`, `userID`, `purpose`, `siteCopy`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'sssiiss',
            [$reference, $sealed, $keyName, $redirectID, $userID, $purpose, siteCopyRowValue($copy)]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        // 🔒 Never the address, nor the database's own words (they may hold it).
        throw new ContentStoreException('The address could not be stored safely, so it was not stored.');
    }

    return CUERCODE_LINK_ADDRESS_PREFIX . $reference;
}

/**
 * ✍️ The same for a note that must never stop the work it is about (a log
 *    line, a review flag). An address that cannot be stored safely is left
 *    out: null.
 *
 * @param string|null $address
 * @param string      $purpose
 * @param int|null    $redirectID
 * @param int|null    $userID
 * @return string|null
 */
function linkAddressStoreQuietly(#[\SensitiveParameter] ?string $address, string $purpose, ?int $redirectID, ?int $userID): ?string
{
    if ($address === null) {
        return null;
    }
    try {
        return linkAddressStore($address, $purpose, $redirectID, $userID);
    } catch (ContentStoreException $e) {
        if (function_exists('logError')) {
            logError('error', 'An address was left out of a record, because it could not be stored safely', 'purpose: ' . $purpose);
        }
        return null;
    }
}

/**
 * 🔗 Say which link a stored address belongs to, once the link has a number.
 *
 * @param string $stored     What linkAddressStore() answered
 * @param int    $redirectID
 * @return void
 */
function linkAddressBelongsTo(string $stored, int $redirectID): void
{
    if (!linkAddressIsReference($stored)) {
        return;
    }

    $stmt = dbQuery(
        'UPDATE `tblLinkAddresses` SET `redirectID` = ?, `updatedAt` = CURRENT_TIMESTAMP WHERE `addressRef` = ?',
        'is',
        [$redirectID, substr($stored, strlen(CUERCODE_LINK_ADDRESS_PREFIX))]
    );
    $stmt->close();
}

// ==============================================================================
// 📖 Reading an address
// ==============================================================================

/**
 * 🧾 The addresses opened while this page is answered, so that a list does
 *    not decrypt the same one twice.
 *
 * @param array<string, string>|null $add    Reference => address to remember
 * @param bool                       $forget Forget everything
 * @return array<string, string>
 */
function linkAddressRemembered(#[\SensitiveParameter] ?array $add = null, bool $forget = false): array
{
    static $known = [];

    if ($forget) {
        $known = [];
    }
    if ($add !== null) {
        if (count($known) + count($add) > CUERCODE_LINK_ADDRESS_REMEMBER) {
            $known = [];
        }
        $known = array_merge($known, $add);
    }

    return $known;
}

/**
 * 📖 Turn the references in these rows back into addresses. A column that
 *    holds a plain address, nothing, or is not in the row is left alone. An
 *    address that was emptied comes back as ''.
 *
 * @param array<int|string, array<string, mixed>> $rows
 * @param array<int, string>                      $columns
 * @param bool                                    $tolerant True = an address that cannot be opened comes back as ''
 *                                                          and the row gets addressUnreadable = true. Only for work that
 *                                                          must go on without it, such as taking a link down.
 * @param string                                  $dailyLog A short name, for work that is repeated every minute: the
 *                                                          line in the error log is then written at most once a day
 * @return array<int|string, array<string, mixed>>
 *
 * @throws ContentStoreException When one cannot be opened (not tolerant)
 */
function linkAddressOpenRows(array $rows, array $columns = ['destinationURL', 'previousDestinationURL'], bool $tolerant = false, string $dailyLog = ''): array
{
    // 1️⃣ Which references are there?
    $wanted = [];
    foreach ($rows as $row) {
        foreach ($columns as $column) {
            if (isset($row[$column]) && linkAddressIsReference($row[$column])) {
                $wanted[(string) $row[$column]] = true;
            }
        }
    }
    if ($wanted === []) {
        return $rows;
    }

    // 2️⃣ Read and open them, a few hundred at a time.
    $open = [];
    $bad  = [];
    foreach (linkAddressRemembered() as $stored => $address) {
        if (isset($wanted[$stored])) {
            $open[$stored] = $address;
            unset($wanted[$stored]);
        }
    }
    $failedKey = '';
    foreach (array_chunk(array_keys($wanted), 200) as $group) {
        $references = [];
        foreach ($group as $stored) {
            $references[] = substr((string) $stored, strlen(CUERCODE_LINK_ADDRESS_PREFIX));
        }
        $stmt = dbQuery(
            'SELECT `addressRef`, `addressText` FROM `tblLinkAddresses` WHERE `addressRef` IN (' . implode(', ', array_fill(0, count($references), '?')) . ')',
            str_repeat('s', count($references)),
            $references
        );
        $found = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'addressText', 'addressRef');
        $stmt->close();

        foreach ($references as $reference) {
            $stored = CUERCODE_LINK_ADDRESS_PREFIX . $reference;
            if (!array_key_exists($reference, $found)) {
                $bad[$stored] = true;
                continue;
            }
            if ($found[$reference] === null) {
                $open[$stored] = '';
                continue;
            }
            try {
                $open[$stored] = contentStoreOpenStyle((string) $found[$reference], linkAddressBinding($reference));
            } catch (ContentStoreException $e) {
                $bad[$stored] = true;
                $failedKey    = $e->keyName;
            }
        }
    }
    linkAddressRemembered($open);

    if ($bad !== []) {
        $writeLine = function_exists('logError');
        if ($writeLine && $dailyLog !== '') {
            // 📝 #225 L6: the same records would fail again a minute later.
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_human_check.php';
            $writeLine = humanCheckStateLogDue('log:' . $dailyLog, 86400);
        }
        if ($writeLine) {
            logError('error', 'A stored link address could not be opened', 'count: ' . count($bad) . ' | key: ' . $failedKey);
        }
        if (!$tolerant) {
            $problem          = new ContentStoreException('A stored address could not be opened (this copy of the site does not hold its key, or it is damaged).');
            $problem->keyName = $failedKey;
            throw $problem;
        }
    }

    // 3️⃣ Put them back in place.
    foreach ($rows as $index => $row) {
        foreach ($columns as $column) {
            if (!isset($row[$column]) || !linkAddressIsReference($row[$column])) {
                continue;
            }
            $stored = (string) $row[$column];
            if (isset($bad[$stored])) {
                $rows[$index][$column]             = '';
                $rows[$index]['addressUnreadable'] = true;
                continue;
            }
            $rows[$index][$column] = $open[$stored];
        }
    }

    return $rows;
}

/**
 * 📖 The same for one row.
 *
 * @param array<string, mixed> $row
 * @param array<int, string>   $columns
 * @param bool                 $tolerant
 * @return array<string, mixed>
 *
 * @throws ContentStoreException
 */
function linkAddressOpenRow(array $row, array $columns = ['destinationURL', 'previousDestinationURL'], bool $tolerant = false): array
{
    return linkAddressOpenRows([$row], $columns, $tolerant)[0];
}

/**
 * 📖 The same for one stored value.
 *
 * @param string $stored
 * @return string
 *
 * @throws ContentStoreException
 */
function linkAddressOpen(string $stored): string
{
    return (string) linkAddressOpenRow(['value' => $stored], ['value'])['value'];
}

// ==============================================================================
// 🧹 Emptying an address
// ==============================================================================

/**
 * 🧹 Empty the addresses of one link that no column refers to any more. Call
 *    it after blanking or replacing an address. What the log, the review flags
 *    and the list of harmful addresses hold is not looked at: those go with
 *    their own keeping time, or with the account (linkAddressForgetForUser()).
 *
 * @param int $redirectID
 * @return int How many were emptied
 */
function linkAddressForgetUnused(int $redirectID): int
{
    if (!linkAddressReady()) {
        return 0;
    }

    $stmt = dbQuery(
        "SELECT `addressRef` FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `emptiedAt` IS NULL AND `purpose` IN ('link', 'check', 'compare')",
        'i',
        [$redirectID]
    );
    $references = array_map('strval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'addressRef'));
    $stmt->close();
    if ($references === []) {
        return 0;
    }

    $used = [];
    $stmt = dbQuery('SELECT `destinationURL`, `previousDestinationURL`, `monitorRemoteURL` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ?', 'i', [$redirectID]);
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        foreach ($row as $value) {
            $used[(string) $value] = true;
        }
    }
    $stmt->close();
    $stmt = dbQuery('SELECT `destinationURL` FROM `tblLinkCheckQueue` WHERE `redirectID` = ?', 'i', [$redirectID]);
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $used[(string) $row['destinationURL']] = true;
    }
    $stmt->close();

    $unused = [];
    foreach ($references as $reference) {
        if (!isset($used[CUERCODE_LINK_ADDRESS_PREFIX . $reference])) {
            $unused[] = $reference;
        }
    }

    return linkAddressEmpty($unused);
}

/**
 * 🧹 The same, for a caller whose work must not fail because of it.
 *
 * @param int $redirectID
 * @return void
 */
function linkAddressForgetUnusedQuietly(int $redirectID): void
{
    try {
        linkAddressForgetUnused($redirectID);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Link addresses no longer used could not be emptied (the daily tidy-up tries again)', 'redirectID: ' . $redirectID . ' | ' . get_class($e));
        }
    }
}

/**
 * 🧹 Empty these addresses. The records stay, with the time.
 *
 * @param array<int, string> $references Identifiers, without "la1:"
 * @return int How many were emptied
 */
function linkAddressEmpty(array $references): int
{
    $emptied = 0;
    foreach (array_chunk($references, 200) as $group) {
        $stmt = dbQuery(
            'UPDATE `tblLinkAddresses` SET `addressText` = NULL, `contentKeyID` = NULL, `emptiedAt` = UTC_TIMESTAMP(), `updatedAt` = CURRENT_TIMESTAMP '
            . 'WHERE `emptiedAt` IS NULL AND `addressRef` IN (' . implode(', ', array_fill(0, count($group), '?')) . ')',
            str_repeat('s', count($group)),
            $group
        );
        $emptied += (int) $stmt->affected_rows;
        $stmt->close();
    }
    linkAddressRemembered(null, true);

    return $emptied;
}

/**
 * 🧹 Empty the address a column referred to, once that column holds something
 *    else. A plain value needs nothing.
 *
 * @param mixed $stored
 * @return void
 */
function linkAddressEmptyStored(mixed $stored): void
{
    if (linkAddressIsReference($stored)) {
        linkAddressEmpty([substr((string) $stored, strlen(CUERCODE_LINK_ADDRESS_PREFIX))]);
    }
}

/**
 * 🧹 The account is being erased: empty every address kept for it, except the
 *    ones its links still need to go on working (the choice made in decision
 *    0050) and the ones still waiting for their safety check; those go when
 *    the link is switched off, or the check is closed. Part of the erasure's
 *    transaction, so a problem stops the erasure.
 *
 * @param int $userID
 * @return int How many were emptied
 */
function linkAddressForgetForUser(int $userID): int
{
    if (!linkAddressReady()) {
        return 0;
    }

    // 📣 #225 M3: the address as it was reported stays while its report is open
    //    (decision 0135) or the code is suspended (decision 0137). It is emptied
    //    when that is over (abuseReportForgetSettledAddresses()).
    $stmt = dbQuery(
        'UPDATE `tblLinkAddresses` AS `a` LEFT JOIN `tblQRRedirects` /* any kind of link */ AS `r` '
        . "ON `r`.`redirectID` = `a`.`redirectID` AND `r`.`destinationURL` = CONCAT('" . CUERCODE_LINK_ADDRESS_PREFIX . "', `a`.`addressRef`) "
        . 'LEFT JOIN `tblLinkCheckQueue` AS `q` ON `q`.`redirectID` = `a`.`redirectID` AND `q`.`status` = \'waiting\' '
        . "AND `q`.`destinationURL` = CONCAT('" . CUERCODE_LINK_ADDRESS_PREFIX . "', `a`.`addressRef`) "
        . 'SET `a`.`addressText` = NULL, `a`.`contentKeyID` = NULL, `a`.`emptiedAt` = UTC_TIMESTAMP(), `a`.`updatedAt` = CURRENT_TIMESTAMP '
        . 'WHERE (`a`.`userID` = ? OR `a`.`redirectID` IN (SELECT `redirectID` FROM (SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `ownerUserID` = ?) AS `theirs`)) '
        . "AND `a`.`purpose` <> 'report' "
        . 'AND `a`.`emptiedAt` IS NULL AND `r`.`redirectID` IS NULL AND `q`.`queueID` IS NULL',
        'ii',
        [$userID, $userID]
    );
    $emptied = (int) $stmt->affected_rows;
    $stmt->close();
    linkAddressRemembered(null, true);

    return $emptied;
}

/**
 * 🧹 Daily: empty stored addresses that nothing refers to (a save that was
 *    given up part-way, a flag or a harmful address whose keeping time has
 *    passed). Young ones are left: their record may still be being written.
 *
 * @param int $limit Most rows looked at
 * @return int How many were emptied
 */
function linkAddressTidy(int $limit = 500): int
{
    if (!linkAddressReady()) {
        return 0;
    }

    $holders = [
        'link'    => ['tblQRRedirects', ['destinationURL', 'previousDestinationURL']],
        'compare' => ['tblQRRedirects', ['monitorRemoteURL']],
        'check'   => ['tblLinkCheckQueue', ['destinationURL']],
        'flag'    => ['tblLinkReviewFlags', ['destinationURL']],
        'hit'     => ['tblLinkSafetyHits', ['destinationURL']],
    ];
    if (recordColumnReady('tblAbuseReports', 'reportedAddress') === true) {
        // 📣 #225 M3: the address as it was when somebody reported it (upgrade 0068).
        $holders['report'] = ['tblAbuseReports', ['reportedAddress']];
    }
    $emptied = 0;
    foreach ($holders as $purpose => $holder) {
        // 🔗 A link's own addresses are found by the link's number, which is
        //    indexed. The other tables are small and are looked through.
        $uses = [];
        foreach ($holder[1] as $column) {
            $match = "`h`.`" . $column . "` = CONCAT('" . CUERCODE_LINK_ADDRESS_PREFIX . "', `a`.`addressRef`)";
            if ($holder[0] === 'tblQRRedirects') {
                $match .= ' AND `h`.`redirectID` = `a`.`redirectID`';
            }
            $uses[] = 'NOT EXISTS (SELECT 1 FROM `' . $holder[0] . '` /* any kind of link */ AS `h` WHERE ' . $match . ')';
        }
        $stmt = dbQuery(
            'SELECT `a`.`addressRef` FROM `tblLinkAddresses` AS `a` WHERE `a`.`emptiedAt` IS NULL AND `a`.`purpose` = ? '
            . 'AND `a`.`createdAt` < DATE_SUB(NOW(), INTERVAL 1 DAY) AND ' . implode(' AND ', $uses) . ' ORDER BY `a`.`createdAt` LIMIT ?',
            'si',
            [$purpose, $limit]
        );
        $references = array_map('strval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'addressRef'));
        $stmt->close();
        $emptied += linkAddressEmpty($references);
    }

    return $emptied;
}

// ==============================================================================
// 🔁 Older addresses, and a new key
// ==============================================================================

/**
 * 📋 Every column that may still hold a plain address, for the job that
 *    encrypts older records. Owner: the SQL for whose address it is.
 *
 * @return array<int, array{table: string, id: string, column: string, purpose: string, link: string, owner: string}>
 */
function linkAddressColumns(): array
{
    return [
        ['table' => 'tblQRRedirects', 'id' => 'redirectID', 'column' => 'destinationURL', 'purpose' => 'link', 'link' => '`redirectID`', 'owner' => '`ownerUserID`'],
        ['table' => 'tblQRRedirects', 'id' => 'redirectID', 'column' => 'previousDestinationURL', 'purpose' => 'link', 'link' => '`redirectID`', 'owner' => '`ownerUserID`'],
        ['table' => 'tblQRRedirects', 'id' => 'redirectID', 'column' => 'monitorRemoteURL', 'purpose' => 'compare', 'link' => '`redirectID`', 'owner' => '`ownerUserID`'],
        ['table' => 'tblLinkCheckQueue', 'id' => 'queueID', 'column' => 'destinationURL', 'purpose' => 'check', 'link' => '`redirectID`', 'owner' => '`requestedByUserID`'],
        ['table' => 'tblLinkReviewFlags', 'id' => 'flagID', 'column' => 'destinationURL', 'purpose' => 'flag', 'link' => '`redirectID`', 'owner' => '`userID`'],
        ['table' => 'tblLinkSafetyHits', 'id' => 'hitID', 'column' => 'destinationURL', 'purpose' => 'hit', 'link' => '`redirectID`', 'owner' => '`userID`'],
    ];
}

/**
 * 🔎 The condition "this column still holds a plain address". PURE.
 *
 * @param string $column
 * @return string
 */
function linkAddressPlainSql(string $column): string
{
    return '`' . $column . "` IS NOT NULL AND `" . $column . "` <> '' AND `" . $column . "` NOT LIKE '" . CUERCODE_LINK_ADDRESS_PREFIX . "%'";
}

/**
 * 🔁 One turn of the every-minute job that encrypts older records
 *    (contentResealRun(), which has already checked the switch, the keys and
 *    the copies): move plain addresses out of their old columns, and encrypt
 *    those written with an older key again.
 *
 * A test site only touches links made on it; the other tables have no copy
 * on their rows, so the live site does those.
 *
 * @param string                              $copy
 * @param array{name: string, key: string}    $write
 * @param int                                 $limit Most records per column
 * @param callable(): bool                    $goOn
 * @return array{done: int, stuck: int, left: int}
 */
function linkAddressReseal(string $copy, #[\SensitiveParameter] array $write, int $limit, callable $goOn): array
{
    $answer = ['done' => 0, 'stuck' => 0, 'left' => 0];
    if (!linkAddressReady() || !siteCopyIsKnown($copy)) {
        return $answer;
    }

    // 1️⃣ Plain addresses in the old columns.
    foreach (linkAddressColumns() as $place) {
        $own = linkAddressOwnSql($place['table'], $copy);
        if ($own === null) {
            continue;
        }
        $where = linkAddressPlainSql($place['column']) . $own['sql'];
        $stmt  = dbQuery(
            'SELECT `' . $place['id'] . '` AS `number`, `' . $place['column'] . '` AS `address`, ' . $place['link'] . ' AS `link`, ' . $place['owner'] . ' AS `owner` '
            . 'FROM `' . $place['table'] . '` /* any kind of link */ WHERE ' . $where . ' LIMIT ' . max(1, $limit),
            $own['types'],
            $own['params']
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if (!$goOn()) {
                break 2;
            }
            if (linkAddressMoveOne($place, $row, $copy, $write)) {
                $answer['done']++;
            }
        }
    }

    // 2️⃣ Addresses under another key.
    $own  = linkAddressOwnSql('tblLinkAddresses', $copy);
    $stmt = dbQuery(
        'SELECT `addressID`, `addressRef`, `addressText` FROM `tblLinkAddresses` WHERE `contentKeyID` IS NOT NULL AND `contentKeyID` <> ?' . $own['sql'] . ' ORDER BY RAND() LIMIT ' . max(1, $limit),
        's' . $own['types'],
        array_merge([$write['name']], $own['params'])
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $row) {
        if (!$goOn()) {
            break;
        }
        $binding = linkAddressBinding((string) $row['addressRef']);
        try {
            $plain = contentStoreOpenStyle((string) $row['addressText'], $binding);
            $new   = contentStoreSealStyle($plain, $binding, $write['name'], $write['key']);
            if (contentStoreOpenStyle($new, $binding, [$write['name'] => $write['key']]) !== $plain) {
                throw new ContentStoreException('The new copy could not be opened.');
            }
        } catch (ContentStoreException $e) {
            $answer['stuck']++;
            continue;
        }
        // 🔒 Only while it is still exactly what was read.
        $stmt = dbQuery(
            'UPDATE `tblLinkAddresses` SET `addressText` = ?, `contentKeyID` = ?, `updatedAt` = CURRENT_TIMESTAMP WHERE `addressID` = ? AND `addressText` = ?',
            'ssis',
            [$new, $write['name'], (int) $row['addressID'], (string) $row['addressText']]
        );
        $answer['done'] += (int) $stmt->affected_rows;
        $stmt->close();
    }

    // 3️⃣ What is left, for the job's "done" and the admin page.
    $answer['left'] = linkAddressWaiting($copy, $write['name']);

    return $answer;
}

/**
 * 🧪 Which rows of a table this copy may bring into line: the live site all of
 *    them, a test site only links and addresses written on it.
 *
 * @param string $table
 * @param string $copy
 * @return array{sql: string, types: string, params: array<int, string>}|null Null = none
 */
function linkAddressOwnSql(string $table, string $copy): ?array
{
    if ($copy === 'live') {
        return ['sql' => '', 'types' => '', 'params' => []];
    }
    if (!in_array($table, ['tblQRRedirects', 'tblLinkAddresses'], true)) {
        return null;
    }

    return siteCopyRowOwnSqlFor($copy, siteCopyRowsReady());
}

/**
 * 🔁 Move one plain address out of its old column. Both changes are one
 *    transaction, and the column changes only while it still holds exactly
 *    the address that was read.
 *
 * @param array<string, string>            $place From linkAddressColumns()
 * @param array<string, mixed>             $row
 * @param string                           $copy
 * @param array{name: string, key: string} $write
 * @return bool
 */
function linkAddressMoveOne(array $place, #[\SensitiveParameter] array $row, string $copy, #[\SensitiveParameter] array $write): bool
{
    $link = null;
    if ($row['link'] !== null) {
        $link = (int) $row['link'];
    }
    $owner = null;
    if ($row['owner'] !== null) {
        $owner = (int) $row['owner'];
    }
    // 🕒 tblQRRedirects dates every change by itself; this is not one.
    $keepDate = '';
    if ($place['table'] === 'tblQRRedirects') {
        $keepDate = ', `updatedAt` = `updatedAt`';
    }

    $db = getDB();
    $db->begin_transaction();
    try {
        $stored = linkAddressStoreSealed((string) $row['address'], $place['purpose'], $link, $owner, $copy, $write['name'], $write['key']);
        $stmt   = dbQuery(
            'UPDATE `' . $place['table'] . '` /* any kind of link */ SET `' . $place['column'] . '` = ?' . $keepDate . ' WHERE `' . $place['id'] . '` = ? AND BINARY `' . $place['column'] . '` = BINARY ?',
            'sis',
            [$stored, (int) $row['number'], (string) $row['address']]
        );
        $moved = ($stmt->affected_rows === 1);
        $stmt->close();
        if (!$moved || linkAddressOpen($stored) !== (string) $row['address']) {
            $db->rollback();
            linkAddressRemembered(null, true);
            return false;
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        linkAddressRemembered(null, true);
        throw $e;
    }

    return true;
}

/**
 * 🔢 How many addresses are still plain, or under another key.
 *
 * @param string $copy
 * @param string $keyName The current key
 * @return int
 */
function linkAddressWaiting(string $copy, string $keyName): int
{
    if (!linkAddressReady()) {
        return 0;
    }

    $total = 0;
    foreach (linkAddressColumns() as $place) {
        $own = linkAddressOwnSql($place['table'], $copy);
        if ($own === null) {
            continue;
        }
        $stmt   = dbQuery('SELECT COUNT(*) AS `total` FROM `' . $place['table'] . '` /* any kind of link */ WHERE ' . linkAddressPlainSql($place['column']) . $own['sql'], $own['types'], $own['params']);
        $total += (int) $stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
    }
    $own    = linkAddressOwnSql('tblLinkAddresses', $copy);
    $stmt   = dbQuery('SELECT COUNT(*) AS `total` FROM `tblLinkAddresses` WHERE `contentKeyID` IS NOT NULL AND `contentKeyID` <> ?' . $own['sql'], 's' . $own['types'], array_merge([$keyName], $own['params']));
    $total += (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();

    return $total;
}

// ==============================================================================
// 🧾 The activity log
// ==============================================================================

/**
 * 📋 The entries in a log line's extra details that hold an address.
 *
 * @return array<int, string>
 */
function linkAddressLogNames(): array
{
    return ['remoteTarget', 'savedDestination', 'previousDestination', 'newDestination'];
}

/**
 * 🧾 Take the plain addresses out of older log lines about links: move them to
 *    the encrypted table ($write given), or empty them ($write null, for an
 *    account being erased). Only lines written before addresses were encrypted
 *    hold any.
 *
 * @param string                                $ownerSql   Extra condition on tblActivityLog
 * @param string                                $types
 * @param array<int, mixed>                     $params
 * @param string                                $copy
 * @param array{name: string, key: string}|null $write
 * @param int                                   $limit
 * @param int                                   $after    Only lines with a higher number than this
 * @return array{done: int, more: bool, last: int}
 */
function linkAddressCleanLogLines(string $ownerSql, string $types, array $params, string $copy, #[\SensitiveParameter] ?array $write, int $limit, int $after = 0): array
{
    $stmt = dbQuery(
        "SELECT `activityID`, `entityID`, `userID`, `additionalData` FROM `tblActivityLog` WHERE `entityType` = 'redirect' AND `additionalData` LIKE '%\"http%' AND `activityID` > ?" . $ownerSql . ' ORDER BY `activityID` LIMIT ' . max(1, $limit),
        'i' . $types,
        array_merge([$after], $params)
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $done = 0;
    $last = $after;
    foreach ($rows as $row) {
        $last = (int) $row['activityID'];
        $data = json_decode((string) $row['additionalData'], true);
        if (!is_array($data)) {
            continue;
        }
        $link = null;
        if ($row['entityID'] !== null) {
            $link = (int) $row['entityID'];
        }
        $user = null;
        if ($row['userID'] !== null) {
            $user = (int) $row['userID'];
        }
        $changed = false;
        foreach (linkAddressLogNames() as $name) {
            if (!isset($data[$name]) || !is_string($data[$name]) || $data[$name] === '' || linkAddressIsReference($data[$name])) {
                continue;
            }
            if ($write === null) {
                $data[$name] = null;
            } else {
                $data[$name] = linkAddressStoreSealed($data[$name], 'log', $link, $user, $copy, $write['name'], $write['key']);
            }
            $changed = true;
        }
        if (!$changed) {
            continue;
        }
        $stmt = dbQuery(
            'UPDATE `tblActivityLog` SET `additionalData` = ? WHERE `activityID` = ?',
            'si',
            [json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int) $row['activityID']]
        );
        $stmt->close();
        $done++;
    }

    return ['done' => $done, 'more' => (count($rows) >= $limit), 'last' => $last];
}

/**
 * 🔁 The hourly part of the every-minute job: encrypt the addresses in log
 *    lines written before addresses were encrypted. On the live site only (a
 *    log line does not say which copy's link it is about).
 *
 * @param string                           $copy
 * @param array{name: string, key: string} $write
 * @param callable(): bool                 $goOn
 * @return array{done: int, finished: bool}
 */
function linkAddressResealLogLines(string $copy, #[\SensitiveParameter] array $write, callable $goOn): array
{
    $answer = ['done' => 0, 'finished' => false];
    if ($copy !== 'live' || !linkAddressReady()) {
        $answer['finished'] = true;
        return $answer;
    }

    $after = 0;
    while ($goOn()) {
        $step            = linkAddressCleanLogLines('', '', [], $copy, $write, 100, $after);
        $answer['done'] += $step['done'];
        $after           = $step['last'];
        if (!$step['more']) {
            $answer['finished'] = true;
            break;
        }
    }

    return $answer;
}

/**
 * 🧹 The account is being erased: empty the plain addresses in every older log
 *    line about its links, whoever wrote the line. Part of the erasure's
 *    transaction.
 *
 * @param int $userID
 * @return int How many lines were changed
 */
function linkAddressEmptyLogLinesOf(int $userID): int
{
    $links = dbQuery('SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `ownerUserID` = ?', 'i', [$userID]);
    $ids   = array_map('intval', array_column($links->get_result()->fetch_all(MYSQLI_ASSOC), 'redirectID'));
    $links->close();

    $changed = 0;
    foreach (array_chunk($ids, 200) as $group) {
        $after = 0;
        do {
            $step = linkAddressCleanLogLines(
                ' AND `entityID` IN (' . implode(', ', array_fill(0, count($group), '?')) . ')',
                str_repeat('i', count($group)),
                $group,
                '',
                null,
                500,
                $after
            );
            $changed += $step['done'];
            $after    = $step['last'];
        } while ($step['more']);
    }

    return $changed;
}
