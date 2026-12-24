<?php

/**
 * ==============================================================================
 * 📦 CueRCode - PHP client: make, find, download, change and delete QR codes
 * ==============================================================================
 *
 * Path: _includes/downloads/php-client/CueRCodeClient.php (the one master copy)
 *
 * One file, nothing else to install. PHP 8.4, 8.5 or 8.6 with the "curl"
 * extension. Get the newest copy, its version and its fingerprint from
 * https://cuercode.net/developers/php-client/ and please do not change it: put
 * your own code around it instead.
 *
 *     require __DIR__ . '/CueRCodeClient.php';
 *     $cuercode = new CueRCodeClient(getenv('CUERCODE_API_KEY'));
 *     $picture  = $cuercode->make('url', ['url' => 'https://example.com/'], ['format' => 'svg'], ['external_ref' => 'page:7']);
 *     file_put_contents('page-7.svg', $picture['bytes']);
 *
 * 🔑 Use it on your server only, never in a web page or a mobile app: anybody
 *    who has the key can use your account. Keep the key in a setting outside
 *    your web folder and outside your code.
 *
 * What it takes care of:
 *   - A picture always comes back as its bytes and its type, whatever the
 *     format (the API itself sends SVG as text and the others encoded).
 *   - Each code that is kept gets a label of its own. When an answer is lost on
 *     the way, this file sends the same request again with the same label
 *     itself, so one call here never makes a second code.
 *     ⚠️ That promise holds only for the retries made INSIDE one call to
 *     make(), makeBarcode() or makePicture(): if the whole call still fails
 *     (the time you set runs out, or your own program is cut off first), the
 *     label is lost unless you catch it. Give your own 'idempotency_key' in
 *     $options to begin with, or read it back from CueRCodeClientError's
 *     $idempotencyKey and pass that same value in if you try again later -
 *     either way, the same label means the same one code.
 *   - When the service is busy, or you have made many calls (429, 503), it
 *     waits as long as it is told to and tries again, but all of it together
 *     never takes longer than the time limit you set. A request that is wrong
 *     (400, 401, 403 and so on) is not tried again.
 *   - https only, and the server's certificate is always checked. It never
 *     follows a redirect, and stops reading an answer that is too large.
 *   - The key is in no error message, and dumping or storing the object does
 *     not show it.
 *
 * Everything that goes wrong arrives as a CueRCodeClientError. Catch it: your
 * page must still work when CueRCode cannot be reached.
 *
 * @package     CueRCode
 * @subpackage  PHP client
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         https://cuercode.net/developers/integration/ - the guide
 */

/**
 * 🚨 Something went wrong. The message is for you, not for your visitors.
 */
final class CueRCodeClientError extends RuntimeException
{
    /**
     * @param string      $message        What went wrong, in words
     * @param string      $errorCode      The API's code, such as INVALID_API_KEY, or one of
     *                                    this file's own: NOT_SENT, NO_ANSWER, NOT_SECURE,
     *                                    TOO_LARGE, NOT_UNDERSTOOD
     * @param int         $httpStatus     The HTTP status, or 0 when there was no answer
     * @param int|null    $retryAfter     Seconds to wait before trying again, when that is known
     * @param string|null $idempotencyKey Set only by make(), makeBarcode() and
     *                                    makeWithoutKeeping() when the call that failed was
     *                                    making a code of its own: the label that was sent
     *                                    (yours, or one made up for you). Try again with THIS
     *                                    same value as your own 'idempotency_key' option, and
     *                                    there is still never a second code - even though this
     *                                    call itself has given up.
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 0,
        public readonly ?int $retryAfter = null,
        public readonly ?string $idempotencyKey = null
    ) {
        parent::__construct($message, $httpStatus);
    }

    /**
     * ⏳ May the same request work later, without changing anything?
     *
     * @return bool
     */
    public function mayWorkLater(): bool
    {
        return $this->errorCode === 'NO_ANSWER' || in_array($this->httpStatus, [429, 502, 503, 504], true) || $this->errorCode === 'IDEMPOTENCY_IN_PROGRESS';
    }
}

/**
 * 📦 The client. Make one object and use it for all your calls.
 */
final class CueRCodeClient
{
    /** @var string The version of this file. */
    public const VERSION = '1.1.0';

    /** @var string The live site. */
    public const LIVE_ADDRESS = 'https://cuercode.net';

    /**
     * @var \SensitiveParameterValue The API key, wrapped. PHP's own rule for a
     * sensitive value: var_dump(), print_r() and var_export() show it as an
     * empty SensitiveParameterValue, never the key itself - including
     * through (array) $client or var_export($client), which __debugInfo()
     * below does NOT control (it only changes var_dump() and print_r()).
     * Read the real value only through ->getValue(), and only where it must
     * be sent or matched against text the API already allows us to reveal.
     */
    private readonly \SensitiveParameterValue $apiKey;

    /** @var string The site, without a slash at the end. */
    private readonly string $address;

    /**
     * 🔧 Set it up. Nothing is sent yet.
     *
     * @param string      $apiKey         Your API key
     * @param string      $address        The site: LIVE_ADDRESS, or a test site you were given
     * @param int         $totalSeconds   The longest one call may take in all, 1 or more: every try and
     *                                    every wait together. Keep it short while a visitor waits.
     * @param string|null $caFile         A file of extra trusted certificate authorities, for a
     *                                    server without a list of its own. Checking is never off.
     * @param int         $maxAnswerBytes The largest answer that is read
     * @throws CueRCodeClientError When something here cannot be right
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        string $address = self::LIVE_ADDRESS,
        private readonly int $totalSeconds = 20,
        private readonly ?string $caFile = null,
        private readonly int $maxAnswerBytes = 20971520
    ) {
        // 🔑 Checked here, so a slip (or a line break that could add a header) is
        //    found before anything is sent. The message never holds the key.
        if (preg_match('/^cuercode_[0-9a-f]{40}$/D', $apiKey) !== 1) {
            throw new CueRCodeClientError('This is not a CueRCode API key: it starts with cuercode_ and has 49 characters.', 'NOT_SENT');
        }
        // 🔒 https and a host name only: no path, no name and password.
        if (preg_match('#^https://[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?/?$#D', $address) !== 1) {
            throw new CueRCodeClientError('The address must look like https://cuercode.net, with https and without a path.', 'NOT_SENT');
        }
        if ($totalSeconds < 1 || $maxAnswerBytes < 1) {
            throw new CueRCodeClientError('The time limit and the size limit must be 1 or more.', 'NOT_SENT');
        }
        if (!function_exists('curl_init')) {
            throw new CueRCodeClientError('PHP\'s "curl" extension is needed.', 'NOT_SENT');
        }

        $this->apiKey  = new \SensitiveParameterValue($apiKey);
        $this->address = rtrim($address, '/');
    }

    // --------------------------------------------------------------------------
    // 🖼️ Making codes
    // --------------------------------------------------------------------------

    /**
     * 🖼️ Make a QR code that is kept, so it can be found and downloaded later.
     *
     * $options, all optional:
     *   - 'external_ref'    your own reference, such as "link:123", to find it by.
     *                       Never a name, an email address or anything secret.
     *   - 'keep_days'       how long to keep it; -1 until it is deleted.
     *   - 'idempotency_key' your own label for this one code (a new random one
     *                       otherwise). Store it with your job first and use it
     *                       again if your program was cut off: there will still
     *                       be one code. If you did not give your own and this
     *                       call still fails, catch CueRCodeClientError and keep
     *                       its $idempotencyKey: pass that back in next time.
     *
     * Dynamic codes ("dynamic_url") cannot be made with this version.
     *
     * @param string               $type          The type, such as "url" (GET /types lists them)
     * @param array<string, mixed> $input         What the code says, such as ['url' => 'https://...']
     * @param array<string, mixed> $customization Its look, such as ['format' => 'svg']
     * @param array<string, mixed> $options
     * @return array{uuid: string|null, bytes: string, type: string, format: string, external_ref: string|null, keep_until: string|null, repeated: bool, notes: array<int, string>}
     * @throws CueRCodeClientError
     */
    public function make(string $type, #[\SensitiveParameter] array $input, array $customization = [], array $options = []): array
    {
        return $this->makePicture('generate', $this->codeRequest($type, $input, $customization), $options);
    }

    /**
     * 🫥 Make a QR code of which CueRCode keeps nothing: you get the picture, and
     *    it cannot be found, downloaded or changed later. "uuid" is null.
     *
     * @param string               $type
     * @param array<string, mixed> $input
     * @param array<string, mixed> $customization
     * @return array{uuid: string|null, bytes: string, type: string, format: string, external_ref: string|null, keep_until: string|null, repeated: bool, notes: array<int, string>}
     * @throws CueRCodeClientError
     */
    public function makeWithoutKeeping(string $type, #[\SensitiveParameter] array $input, array $customization = []): array
    {
        return $this->makePicture('generate', $this->codeRequest($type, $input, $customization) + ['store' => false], null);
    }

    /**
     * 📊 Make a barcode that is not a QR code, and keep it.
     *
     * @param string               $symbology Such as "code128" or "ean13"
     * @param string               $data      What the barcode says
     * @param array<string, mixed> $look      The API's "options", such as ['format' => 'svg']
     * @param array<string, mixed> $options   As for make()
     * @return array{uuid: string|null, bytes: string, type: string, format: string, external_ref: string|null, keep_until: string|null, repeated: bool, notes: array<int, string>}
     * @throws CueRCodeClientError
     */
    public function makeBarcode(string $symbology, #[\SensitiveParameter] string $data, array $look = [], array $options = []): array
    {
        $request = ['symbology' => $symbology, 'data' => $data];
        if ($look !== []) {
            $request['options'] = $look;
        }

        return $this->makePicture('barcode', $request, $options);
    }

    // --------------------------------------------------------------------------
    // 📚 Codes that have been made
    // --------------------------------------------------------------------------

    /**
     * 🔎 Your codes with this reference, saved or not, the newest first (at most
     *    100). An empty list when there are none.
     *
     * Each has "uuid", "external_ref", "type", "format", "label", "created_at",
     * "keep_until" and more; the API's description lists them all.
     *
     * @param string $reference The external_ref given when it was made
     * @return array<int, array<string, mixed>>
     * @throws CueRCodeClientError
     */
    public function findByReference(string $reference): array
    {
        $data = $this->call('GET', 'qrcodes?saved=all&per_page=100&external_ref=' . rawurlencode($reference));
        if (!isset($data['items']) || !is_array($data['items'])) {
            throw $this->notUnderstood();
        }

        return array_values($data['items']);
    }

    /**
     * 📥 The picture of a kept code.
     *
     * @param string $uuid From make() or findByReference()
     * @return array{bytes: string, type: string}
     * @throws CueRCodeClientError
     */
    public function download(string $uuid): array
    {
        $answer = $this->send('GET', 'download/' . $this->checkedUuid($uuid), null, null);
        if ($answer['type'] === '' || str_contains($answer['type'], 'json') || $answer['body'] === '') {
            throw $this->notUnderstood();
        }

        return ['bytes' => $answer['body'], 'type' => $answer['type']];
    }

    /**
     * ✏️ Change a code. A saved code: "label", "is_public", "external_ref" (null
     *    removes it) and "customization". A code you have not saved: only
     *    "external_ref".
     *
     * @param string               $uuid
     * @param array<string, mixed> $changes
     * @return array<string, mixed> The code as it is now
     * @throws CueRCodeClientError
     */
    public function change(string $uuid, array $changes): array
    {
        return $this->call('PATCH', 'qrcodes/' . $this->checkedUuid($uuid), $changes);
    }

    /**
     * 🗑️ Delete a code and its picture. A picture that has been printed still
     *    works for whoever scans it: the code itself holds what it says.
     *
     * @param string $uuid
     * @return void
     * @throws CueRCodeClientError With status 404 when you have no such code
     */
    public function delete(string $uuid): void
    {
        $this->call('DELETE', 'qrcodes/' . $this->checkedUuid($uuid));
    }

    // --------------------------------------------------------------------------
    // 🪪 The key
    // --------------------------------------------------------------------------

    /**
     * 🪪 Does the key work, when does it end, and what is left of its limits? Makes
     *    no code. For a "Test connection" button: do NOT call it on a timer, or
     *    a key you no longer need will never end.
     *
     * @return array<string, mixed> "key", "calls", "saved_codes", "keeping_time",
     *                              "dynamic_codes_on" and "site_copy"
     * @throws CueRCodeClientError
     */
    public function whoAmI(): array
    {
        $data = $this->call('GET', 'me');
        if (!isset($data['key']) || !is_array($data['key'])) {
            throw $this->notUnderstood();
        }

        return $data;
    }

    // --------------------------------------------------------------------------
    // 🙈 The key stays out of dumps and stored sessions
    // --------------------------------------------------------------------------

    /**
     * 🙈 What var_dump() and print_r() show.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['apiKey' => '(hidden)', 'address' => $this->address, 'totalSeconds' => $this->totalSeconds];
    }

    /**
     * 🙈 It cannot be stored: the key would be stored with it.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new CueRCodeClientError('A CueRCodeClient cannot be stored, because it holds the API key. Make a new one when you need it.', 'NOT_SENT');
    }

    // --------------------------------------------------------------------------
    // ⚙️ The inside
    // --------------------------------------------------------------------------

    /**
     * 📝 The body of a request for a QR code.
     *
     * @param string               $type
     * @param array<string, mixed> $input
     * @param array<string, mixed> $customization
     * @return array<string, mixed>
     */
    private function codeRequest(string $type, #[\SensitiveParameter] array $input, array $customization): array
    {
        // 🔗 The API does not take a label for a dynamic code yet, so a lost
        //    answer could leave two of them.
        if ($type === 'dynamic_url') {
            throw new CueRCodeClientError('Dynamic codes cannot be made with this version of the client.', 'NOT_SENT');
        }

        $request = ['type' => $type, 'input' => $input];
        if ($customization !== []) {
            $request['customization'] = $customization;
        }

        return $request;
    }

    /**
     * 🖼️ Ask for a picture and unpack it.
     *
     * @param string                    $route   "generate" or "barcode"
     * @param array<string, mixed>      $request
     * @param array<string, mixed>|null $options Null: nothing is kept, so there is no label
     * @return array{uuid: string|null, bytes: string, type: string, format: string, external_ref: string|null, keep_until: string|null, repeated: bool, notes: array<int, string>}
     */
    private function makePicture(string $route, #[\SensitiveParameter] array $request, ?array $options): array
    {
        $label = null;
        if ($options !== null) {
            $label = bin2hex(random_bytes(16));
            foreach ($options as $name => $value) {
                if ($name === 'idempotency_key') {
                    // 🚫 Printable ASCII only, 1 to 255 characters, and never a
                    //    leading or trailing space: something in between could
                    //    trim one off, so "the same label" sent back later
                    //    would quietly stop matching the one already recorded.
                    if (!is_string($value) || preg_match('/^[\x20-\x7E]{1,255}$/D', $value) !== 1 || preg_match('/^ | $/D', $value) === 1) {
                        throw new CueRCodeClientError('The idempotency_key must be 1 to 255 plain characters, with no space at the start or end.', 'NOT_SENT');
                    }
                    $label = $value;
                } elseif ($name === 'external_ref' || $name === 'keep_days') {
                    $request[$name] = $value;
                } else {
                    throw new CueRCodeClientError('There is no option "' . $name . '".', 'NOT_SENT');
                }
            }
        }

        try {
            $data = $this->call('POST', $route, $request, $label);
        } catch (CueRCodeClientError $error) {
            // 🏷️ This call is giving up, but $label was a code's own label (not
            //    null: that is only makeWithoutKeeping(), which keeps no code
            //    and so needs none). Carry it on the error, so a caller who
            //    catches this can try again later with the SAME label (their
            //    own 'idempotency_key' option) and still never get a second
            //    code, even though this call itself did not succeed.
            if ($label !== null) {
                throw new CueRCodeClientError($error->getMessage(), $error->errorCode, $error->httpStatus, $error->retryAfter, $label);
            }
            throw $error;
        }
        if (!isset($data['image'], $data['mime_type'], $data['format']) || !is_string($data['image']) || !is_string($data['mime_type']) || !is_string($data['format'])) {
            throw $this->notUnderstood();
        }

        // 🎨 SVG comes as the drawing itself, the others as "data:...;base64,...".
        $bytes = $data['image'];
        if (str_starts_with($bytes, 'data:')) {
            $comma = strpos($bytes, ';base64,');
            if ($comma === false) {
                throw $this->notUnderstood();
            }
            $bytes = base64_decode(substr($bytes, $comma + 8), true);
        }
        if (!is_string($bytes) || $bytes === '') {
            throw $this->notUnderstood();
        }

        // 📋 What is not in the answer is null, or empty.
        $data += ['uuid' => null, 'external_ref' => null, 'keep_until' => null, 'repeated' => false, 'notes' => []];

        return [
            'uuid'         => $data['uuid'],
            'bytes'        => $bytes,
            'type'         => $data['mime_type'],
            'format'       => $data['format'],
            'external_ref' => $data['external_ref'],
            'keep_until'   => $data['keep_until'],
            'repeated'     => $data['repeated'],
            'notes'        => $data['notes'],
        ];
    }

    /**
     * 📞 One call that answers in JSON: its "data".
     *
     * @param string                    $method
     * @param string                    $route
     * @param array<string, mixed>|null $request
     * @param string|null               $label
     * @return array<string, mixed>
     */
    private function call(string $method, string $route, #[\SensitiveParameter] ?array $request = null, ?string $label = null): array
    {
        $body = null;
        if ($request !== null) {
            $body = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                throw new CueRCodeClientError('The request holds text that is not valid UTF-8.', 'NOT_SENT');
            }
        }

        $answer  = $this->send($method, $route, $body, $label);
        $decoded = json_decode($answer['body'], true);
        if (!is_array($decoded) || !isset($decoded['success'], $decoded['data']) || $decoded['success'] !== true || !is_array($decoded['data'])) {
            throw $this->notUnderstood();
        }

        return $decoded['data'];
    }

    /**
     * 🔁 Send a request until there is an answer, a refusal, or no time left.
     *
     * Sending again is safe for every call here: a code that is kept carries a
     * label, and the others change nothing the second time.
     *
     * @param string      $method
     * @param string      $route
     * @param string|null $body
     * @param string|null $label
     * @return array{status: int, type: string, retryAfter: int|null, body: string} Always a success (200 to 299)
     */
    private function send(string $method, string $route, #[\SensitiveParameter] ?string $body, ?string $label): array
    {
        $end   = hrtime(true) / 1e9 + $this->totalSeconds;
        $pause = 1.0;
        $tries = 0;
        // 🗑️ The problem that made the LAST try happen, so a 404 can be judged
        //    by what came before it (see below). Null for the very first try.
        $previousProblem = null;
        while (true) {
            $tries++;
            $answer = null;
            try {
                $answer  = $this->sendOnce($method, $route, $body, $label, $end - hrtime(true) / 1e9);
                $problem = $this->problemOf($answer);
            } catch (CueRCodeClientError $error) {
                $problem = $error;
            }
            if ($problem === null) {
                return $answer;
            }
            // 🗑️ A DELETE may have worked with its answer lost on the way back -
            //    but only when the try just before THIS one left that genuinely
            //    unclear: no answer at all, or a gateway fault (502, 504) that
            //    could have happened on either side of the server doing the
            //    delete. When the try before this one gave a clear answer
            //    instead (429 too many calls, 503 busy, or anything else), the
            //    server told us plainly that it had NOT deleted anything yet,
            //    so a 404 now means the code was never there, or is already
            //    gone for some other reason - never a lost answer to mask.
            if ($method === 'DELETE' && $problem->httpStatus === 404 && $previousProblem !== null
                && ($previousProblem->errorCode === 'NO_ANSWER' || in_array($previousProblem->httpStatus, [502, 504], true))
            ) {
                return ['status' => 200, 'type' => 'application/json', 'retryAfter' => null, 'body' => '{"success":true,"data":{}}'];
            }
            if (!$problem->mayWorkLater()) {
                throw $problem;
            }

            // ⏳ As long as we are told, or else 1, 2, 4... seconds; a little more,
            //    so that many programs do not all come back at once.
            $wait = $pause;
            if ($problem->retryAfter !== null) {
                $wait = (float) $problem->retryAfter;
            }
            $wait  += random_int(0, 250) / 1000;
            $pause *= 2;
            // 🛑 No point in waiting when there is no time left to send it again.
            if (hrtime(true) / 1e9 + $wait + 0.5 > $end) {
                throw $problem;
            }
            usleep((int) ($wait * 1000000));
            $previousProblem = $problem;
        }
    }

    /**
     * 🌐 Send it once.
     *
     * @param string      $method
     * @param string      $route
     * @param string|null $body
     * @param string|null $label
     * @param float       $secondsLeft
     * @return array{status: int, type: string, retryAfter: int|null, body: string}
     */
    private function sendOnce(string $method, string $route, #[\SensitiveParameter] ?string $body, ?string $label, float $secondsLeft): array
    {
        $headers = ['X-API-Key: ' . $this->apiKey->getValue(), 'Accept: application/json', 'Expect:'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($label !== null) {
            $headers[] = 'Idempotency-Key: ' . $label;
        }

        // ⏱️ One try gets at most half of all the time (or 1 second), so that one
        //    connection that hangs leaves time for another try.
        $milliseconds = (int) (1000 * max(0.1, min($secondsLeft, max(1.0, $this->totalSeconds / 2))));

        $answer   = ['status' => 0, 'type' => '', 'retryAfter' => null, 'body' => ''];
        $tooLarge = false;
        $size     = 0;
        $options  = [
            CURLOPT_URL               => $this->address . '/api/v1/' . $route,
            CURLOPT_CUSTOMREQUEST     => $method,
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_USERAGENT         => 'CueRCode-PHP-client/' . self::VERSION,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_SSLVERSION        => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_TIMEOUT_MS        => $milliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_HEADERFUNCTION    => static function ($handle, string $line) use (&$answer, &$size, &$tooLarge): int {
                $size += strlen($line);
                // 🧾 Far more than any real answer's headers.
                if ($size > 65536) {
                    $tooLarge = true;
                    return 0;
                }
                if (preg_match('/^content-type:\s*([^;\s]+)/i', $line, $match) === 1) {
                    $answer['type'] = strtolower($match[1]);
                }
                if (preg_match('/^retry-after:\s*(.+?)\s*$/i', $line, $match) === 1) {
                    if (preg_match('/^\d{1,9}$/D', $match[1]) === 1) {
                        $answer['retryAfter'] = (int) $match[1];
                    } else {
                        $moment = strtotime($match[1]);
                        if ($moment !== false) {
                            $answer['retryAfter'] = max(0, $moment - time());
                        }
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION     => function ($handle, string $piece) use (&$answer, &$tooLarge): int {
                if (strlen($answer['body']) + strlen($piece) > $this->maxAnswerBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $answer['body'] .= $piece;
                return strlen($piece);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->caFile !== null) {
            $options[CURLOPT_CAINFO] = $this->caFile;
        }

        $handle = curl_init();
        // 🛡️ An option that cannot be set, such as the certificate check, must
        //    stop everything.
        if ($handle === false || curl_setopt_array($handle, $options) !== true) {
            throw new CueRCodeClientError('PHP\'s "curl" extension cannot make a safe connection on this server.', 'NOT_SENT');
        }
        $worked          = curl_exec($handle);
        $problem         = curl_errno($handle);
        $answer['status'] = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($tooLarge) {
            throw new CueRCodeClientError('The answer was larger than allowed, so it was not read.', 'TOO_LARGE');
        }
        if ($worked !== true) {
            // 🔒 Certificates and secure connections: trying again does not help.
            //    51 and 60 = certificate not trusted or for another name; the rest
            //    are other faults of that kind. (35 is not here: a connection
            //    that is cut while it is being made secure gives it too.)
            if (in_array($problem, [51, 58, 59, 60, 66, 77, 80, 82, 83], true)) {
                throw new CueRCodeClientError('There is no secure connection to CueRCode: its certificate could not be checked, or is not right (curl ' . $problem . ').', 'NOT_SECURE');
            }
            throw new CueRCodeClientError('CueRCode did not answer in time, or the answer was cut off (curl ' . $problem . ').', 'NO_ANSWER');
        }

        return $answer;
    }

    /**
     * 🚦 What is wrong with this answer? Null when nothing is.
     *
     * @param array{status: int, type: string, retryAfter: int|null, body: string} $answer
     * @return CueRCodeClientError|null
     */
    private function problemOf(#[\SensitiveParameter] array $answer): ?CueRCodeClientError
    {
        $status = $answer['status'];
        if ($status >= 200 && $status <= 299) {
            // ✂️ An answer that stops half-way, when the server did not say how
            //    long it would be: as good as none.
            if (str_contains($answer['type'], 'json') && !json_validate($answer['body'])) {
                return new CueRCodeClientError('The answer from CueRCode was cut off.', 'NO_ANSWER');
            }
            return null;
        }
        if ($status >= 300 && $status <= 399) {
            return new CueRCodeClientError('The answer points to another address, which is never followed. Check the address you use.', 'NOT_UNDERSTOOD', $status);
        }

        // 💬 The API's own words, when it is the API that answered.
        $code    = 'NOT_UNDERSTOOD';
        $message = 'There was no usable answer';
        $decoded = json_decode($answer['body'], true);
        if (is_array($decoded)) {
            if (isset($decoded['error_code']) && is_string($decoded['error_code'])) {
                $code = $decoded['error_code'];
            }
            if (isset($decoded['message']) && is_string($decoded['message'])) {
                $message = $decoded['message'];
            }
        }
        // 🔑 The API never repeats a key; something in between might.
        $code    = substr(str_replace($this->apiKey->getValue(), '(key)', $code), 0, 100);
        $message = substr(str_replace($this->apiKey->getValue(), '(key)', $message), 0, 1000) . ' (HTTP ' . $status . ' ' . $code . ')';

        return new CueRCodeClientError($message, $code, $status, $answer['retryAfter']);
    }

    /**
     * ❓ An answer that is not what the API sends.
     *
     * @return CueRCodeClientError
     */
    private function notUnderstood(): CueRCodeClientError
    {
        return new CueRCodeClientError('The answer was not one CueRCode gives. Check the address you use.', 'NOT_UNDERSTOOD', 200);
    }

    /**
     * 🔢 A code's id, checked before it becomes part of an address.
     *
     * @param string $uuid
     * @return string
     */
    private function checkedUuid(string $uuid): string
    {
        if (preg_match('/^[0-9a-fA-F-]{36}$/D', $uuid) !== 1) {
            throw new CueRCodeClientError('This is not the id of a code.', 'NOT_SENT');
        }

        return $uuid;
    }
}
