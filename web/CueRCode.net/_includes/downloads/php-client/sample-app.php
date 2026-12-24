<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Sample app for the PHP client
 * ==============================================================================
 *
 * Path: _includes/downloads/php-client/sample-app.php (the one master copy)
 *
 * A small command-line program that does what a real app would: it tests the
 * connection, makes a QR code for one of its own pages, finds it again by its
 * own reference, keeps the picture in a folder of its own, and deletes it.
 *
 * Put it next to CueRCodeClient.php, outside your web folder. Set your key, then:
 *
 *     export CUERCODE_API_KEY=cuercode_...
 *     php sample-app.php test
 *     php sample-app.php picture page:7 https://example.com/page-7
 *     php sample-app.php find page:7
 *     php sample-app.php delete page:7
 *
 * On a test site, set CUERCODE_ADDRESS to its address as well. CUERCODE_CA_FILE
 * is only for a server that has no list of certificate authorities of its own.
 *
 * It ends with 0 when all went well, 1 when something went wrong and 2 when it
 * was not used as shown above.
 *
 * @package     CueRCode
 * @subpackage  PHP client
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         https://cuercode.net/developers/integration/ - the guide
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'CueRCodeClient.php';

/**
 * 🖼️ The file with the picture for one of our pages.
 *
 * Copy this idea into your own app: look in your own folder first, so showing a
 * page does not depend on CueRCode. Ask CueRCode only when there is no picture
 * yet, and send our own fixed label (the idempotency key) rather than
 * searching for a code made earlier by its reference first: the same label
 * means the same one code comes back even if two visitors at once, or a
 * program that was cut off, both ask for it, so there is nothing to search for.
 *
 * @param CueRCodeClient $cuercode
 * @param string         $reference Our own reference for the page
 * @param string         $address   The page the code leads to
 * @param string         $folder    Our own folder for pictures
 * @return string The picture's file
 * @throws CueRCodeClientError When there is no picture yet and none could be had
 */
function sampleAppPicture(CueRCodeClient $cuercode, string $reference, string $address, string $folder): string
{
    // 🔗 The address is part of the name: when the page moves, a new code is made.
    $file = $folder . DIRECTORY_SEPARATOR . hash('sha256', $reference . "\n" . $address) . '.svg';
    if (is_file($file)) {
        return $file;
    }

    // 🏷️ A fixed label for the picture as we FIRST ask for it (with keep_days),
    //    so two visitors at once, or a program that was cut off, never make
    //    two codes. One label means one SHAPE of request for good: if we later
    //    have to ask again without "keep_days" (below), that is a different
    //    request, so it gets its OWN fixed label - never this one again, or a
    //    plan that later allows "keep_days" would find this label already
    //    settled for the other shape and be refused (409 IDEMPOTENCY_KEY_REUSED).
    $fingerprint = hash('sha256', $reference . "\n" . $address);
    $look        = ['format' => 'svg'];
    $options     = ['external_ref' => $reference, 'keep_days' => -1, 'idempotency_key' => 'sample-' . $fingerprint];
    try {
        $picture = $cuercode->make('url', ['url' => $address], $look, $options);
    } catch (CueRCodeClientError $error) {
        if ($error->errorCode === 'KEEP_DAYS_OUT_OF_RANGE') {
            // 🕰️ This plan does not keep codes until they are deleted: take the
            //    account's usual time instead. We have the picture anyway. The
            //    request's shape has changed (no "keep_days"), so it gets its
            //    own fixed label - see above.
            unset($options['keep_days']);
            $options['idempotency_key'] = 'sample-nokeepdays-' . $fingerprint;
        } elseif ($error->errorCode === 'IDEMPOTENCY_CODE_DELETED') {
            // 🗑️ We deleted that code less than a day ago and want one again: a
            //    label can never be used again once its code is gone, so send none.
            unset($options['idempotency_key']);
        } else {
            throw $error;
        }

        try {
            $picture = $cuercode->make('url', ['url' => $address], $look, $options);
        } catch (CueRCodeClientError $secondError) {
            // 🗑️ The second try's OWN label can have been used before too (its
            //    code deleted since): drop the label and try once more, so we
            //    still end up with a picture.
            if ($secondError->errorCode === 'IDEMPOTENCY_CODE_DELETED' && isset($options['idempotency_key'])) {
                unset($options['idempotency_key']);
                $picture = $cuercode->make('url', ['url' => $address], $look, $options);
            } else {
                throw $secondError;
            }
        }
    }

    // 💾 First under another name, so nobody ever sees half a picture.
    $temporary = $file . '.' . bin2hex(random_bytes(6));
    if (file_put_contents($temporary, $picture['bytes']) === false || !rename($temporary, $file)) {
        throw new RuntimeException('The picture could not be stored in ' . $folder . '.');
    }

    return $file;
}

/**
 * ▶️ Do what was asked.
 *
 * @param array<int, string> $arguments
 * @return int 0, or 2 when the command is not known
 */
function sampleAppRun(array $arguments): int
{
    $address = getenv('CUERCODE_ADDRESS');
    if ($address === false || $address === '') {
        $address = CueRCodeClient::LIVE_ADDRESS;
    }
    $caFile = getenv('CUERCODE_CA_FILE');
    if ($caFile === false || $caFile === '') {
        $caFile = null;
    }
    $cuercode = new CueRCodeClient((string) getenv('CUERCODE_API_KEY'), $address, 20, $caFile);
    $command  = implode(' ', array_slice($arguments, 1, 1));

    if ($command === 'test' && count($arguments) === 2) {
        $me = $cuercode->whoAmI();
        echo 'The key "' . $me['key']['prefix'] . '..." works on the "' . $me['site_copy'] . '" site.' . PHP_EOL;
        echo 'Calls left today: ' . $me['calls']['per_day']['left'] . ' of ' . $me['calls']['per_day']['allowed'] . '.' . PHP_EOL;
        if ($me['key']['is_old_secret']) {
            echo 'This key has been replaced. Put the new one in before ' . $me['key']['expires_at'] . '.' . PHP_EOL;
        }
        return 0;
    }

    if ($command === 'picture' && count($arguments) === 4) {
        $folder = __DIR__ . DIRECTORY_SEPARATOR . 'pictures';
        if (!is_dir($folder) && !mkdir($folder, 0700)) {
            throw new RuntimeException('The folder ' . $folder . ' could not be made.');
        }
        echo sampleAppPicture($cuercode, $arguments[2], $arguments[3], $folder) . PHP_EOL;
        return 0;
    }

    if ($command === 'find' && count($arguments) === 3) {
        foreach ($cuercode->findByReference($arguments[2]) as $code) {
            echo $code['uuid'] . '  ' . $code['format'] . '  ' . $code['created_at'] . PHP_EOL;
        }
        return 0;
    }

    if ($command === 'delete' && count($arguments) === 3) {
        $deleted = 0;
        foreach ($cuercode->findByReference($arguments[2]) as $code) {
            $cuercode->delete($code['uuid']);
            $deleted++;
        }
        echo 'Codes deleted: ' . $deleted . PHP_EOL;
        return 0;
    }

    fwrite(STDERR, 'Use: test | picture <reference> <address> | find <reference> | delete <reference>' . PHP_EOL);
    return 2;
}

try {
    exit(sampleAppRun($argv));
} catch (CueRCodeClientError $error) {
    // 🌧️ In a web page: show the page without the picture, and log this.
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    if ($error->mayWorkLater()) {
        fwrite(STDERR, 'This may work later.' . PHP_EOL);
    }
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
