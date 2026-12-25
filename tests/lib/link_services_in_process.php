<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - A pretend Go2My.Link and a pretend Google Web Risk, in-process
 * ==============================================================================
 *
 * Path: tests/lib/link_services_in_process.php
 *
 * The transports that fn_go2mylink.php and fn_url_reputation.php call instead
 * of the network, for the real-database scripts about links. Nothing is sent
 * anywhere. LinkServices::$modes says how Go2My.Link behaves next:
 *   down        cannot be reached
 *   lostReply   a new link IS made, but the answer is lost
 *   ownDomain   refuses a new link: one of its own short domains
 *   linkLimit   refuses a new link: the plan's number of links is reached
 *   tooMany     429, wait 60 seconds
 *   takenOnce   the first code tried is taken
 *   eraseBlocked  refuses to erase a link
 *   changeRefused refuses to change where a link leads
 *   changeIgnored says a link was changed, but shows where it led before
 * (The network half of the connection code is tested by test_go2mylink.php.)
 *
 * The place of the stable error names ("error": {"reason": "own_domain"}) and
 * the shape of an erasure's answer follow .claude/plans/web-link-short-links-plan.md;
 * Go2My.Link's own code was not at hand when this was written.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
    exit('Tests only.');
}

/**
 * 🎭 Both services, their memory, and what they were asked.
 */
final class LinkServices
{
    /** @var array<string, array{code: string, destination: string, uuid: string, clicks: int}> The links that exist, by lower-case code. */
    public static array $links = [];

    /** @var array<int, string> "METHOD route" of every request to Go2My.Link. */
    public static array $requests = [];

    /** @var array<int, string> How Go2My.Link behaves now (see above). */
    public static array $modes = [];

    /** @var array<int, string> Codes that were erased. */
    public static array $erased = [];

    /** @var array<int, string> Addresses Google lists as harmful. */
    public static array $harmful = [];

    /** @var array<int, string> Addresses Google was asked about. */
    public static array $asked = [];

    /** @var callable|null Called once, just before the next change of a link is answered. */
    public static $beforeChange = null;

    /** @var bool Can Google not be reached? */
    public static bool $googleDown = false;

    /**
     * 🧹 Forget what was asked and how to behave (the links stay).
     *
     * @return void
     */
    public static function calm(): void
    {
        self::$requests   = [];
        self::$modes      = [];
        self::$asked      = [];
        self::$googleDown = false;
    }

    /**
     * 📨 One answer in the transport's form.
     *
     * @param int                  $status
     * @param array<string, mixed> $body
     * @param int                  $retryAfter
     * @return array<string, mixed>
     */
    private static function answer(int $status, array $body, int $retryAfter = 0): array
    {
        return ['ok' => true, 'status' => $status, 'body' => (string) json_encode($body), 'retryAfter' => $retryAfter, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    }

    /**
     * 📨 A refusal with a stable name.
     *
     * @param int         $status
     * @param string      $reason
     * @param string      $message
     * @param string|null $field
     * @param int         $retryAfter
     * @return array<string, mixed>
     */
    private static function refusal(int $status, string $reason, string $message, ?string $field = null, int $retryAfter = 0): array
    {
        return self::answer($status, ['status' => 'error', 'error' => ['code' => $status, 'reason' => $reason, 'message' => $message, 'field' => $field]], $retryAfter);
    }

    /**
     * 🔗 One link as the look-up shows it.
     *
     * @param array{code: string, destination: string, uuid: string, clicks: int} $link
     * @return array<string, mixed>
     */
    private static function shown(array $link): array
    {
        return [
            'short_code' => $link['code'], 'short_url' => 'https://QRmy.Link/' . $link['code'], 'destination_url' => $link['destination'], 'title' => null, 'is_active' => true,
            'click_count' => $link['clicks'], 'qr_code_external_uuid' => $link['uuid'], 'created_at' => '2026-12-24 10:00:00', 'updated_at' => '2026-12-24 10:00:00', 'start_date' => null, 'end_date' => null,
        ];
    }

    /**
     * 🎭 Go2My.Link.
     *
     * @param array<string, mixed> $request
     * @param int                  $timeout
     * @return array<string, mixed>
     */
    public static function go2mylink(array $request, int $timeout): array
    {
        $route  = substr((string) $request['url'], strlen('https://go2my.test/api/v1/'));
        $method = (string) $request['method'];
        self::$requests[] = $method . ' ' . $route;
        $body = json_decode((string) $request['body'], true);

        if (in_array('down', self::$modes, true)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
        }
        if (in_array('tooMany', self::$modes, true)) {
            return self::refusal(429, 'rate_limited', 'Too many requests.', null, 60);
        }

        if ($method === 'POST' && $route === 'urls') {
            if (in_array('ownDomain', self::$modes, true)) {
                return self::refusal(422, 'own_domain', 'This address is already one of our short links.', 'destination_url');
            }
            if (in_array('linkLimit', self::$modes, true)) {
                return self::refusal(403, 'link_limit_reached', 'You have reached the number of links your plan allows.', 'destination_url');
            }
            $code = (string) $body['custom_code'];
            if (in_array('takenOnce', self::$modes, true)) {
                self::$modes = array_values(array_diff(self::$modes, ['takenOnce']));
                return self::refusal(409, 'code_taken', 'That short code is already in use.', 'custom_code');
            }
            self::$links[strtolower($code)] = ['code' => $code, 'destination' => (string) $body['destination_url'], 'uuid' => strtolower((string) $body['qr_external_uuid']), 'clicks' => 0];
            if (in_array('lostReply', self::$modes, true)) {
                return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 28, 'tooLarge' => false, 'sent' => true];
            }
            return self::answer(201, ['status' => 'success', 'data' => ['short_code' => $code, 'short_url' => 'https://QRmy.Link/' . $code, 'qr_code_external_uuid' => strtolower((string) $body['qr_external_uuid'])]]);
        }

        if (preg_match('#^(urls|erasures)/([A-Za-z0-9_-]+)$#', $route, $match) === 1) {
            $key = strtolower($match[2]);
            if (!isset(self::$links[$key])) {
                return self::refusal(404, 'not_found', 'No such short URL in this account.');
            }
            if ($match[1] === 'erasures' && $method === 'POST') {
                if (in_array('eraseBlocked', self::$modes, true)) {
                    return self::refusal(409, 'link_blocked', 'This link is blocked by our staff, so it cannot be erased now.');
                }
                unset(self::$links[$key]);
                self::$erased[] = $match[2];
                return self::answer(200, ['status' => 'success', 'data' => ['short_code' => $match[2], 'history_erased' => true]]);
            }
            if ($method === 'GET') {
                // 🔎 While the answer to the create is lost, a look-up is too.
                if (in_array('lostReply', self::$modes, true)) {
                    return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
                }
                return self::answer(200, ['status' => 'success', 'data' => self::shown(self::$links[$key])]);
            }
            if ($method === 'PUT') {
                if (in_array('changeRefused', self::$modes, true)) {
                    return self::refusal(403, 'forbidden', 'You may not change this link.');
                }
                if (in_array('changeIgnored', self::$modes, true)) {
                    return self::answer(200, ['status' => 'success', 'data' => self::shown(self::$links[$key])]);
                }
                if (self::$beforeChange !== null) {
                    $now                = self::$beforeChange;
                    self::$beforeChange = null;
                    $now();
                }
                self::$links[$key]['destination'] = (string) $body['destination_url'];
                return self::answer(200, ['status' => 'success', 'data' => self::shown(self::$links[$key])]);
            }
        }

        return self::refusal(404, 'no_such_endpoint', 'The requested endpoint does not exist.');
    }

    /**
     * 🎭 Google Web Risk.
     *
     * @param array<string, mixed> $request
     * @param int                  $timeout
     * @return array<string, mixed>
     */
    public static function google(array $request, int $timeout): array
    {
        $uri = '';
        if (preg_match('/[?&]uri=([^&]*)/', (string) $request['url'], $match) === 1) {
            $uri = rawurldecode($match[1]);
        }
        self::$asked[] = $uri;
        if (self::$googleDown) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'errno' => 28, 'sent' => true];
        }
        if (in_array($uri, self::$harmful, true)) {
            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['threat' => ['threatTypes' => ['MALWARE'], 'expireTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 600)]]), 'errno' => 0, 'sent' => true];
        }
        return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
    }

    /**
     * ⚙️ The options that put both pretend services in place.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function options(array $extra = []): array
    {
        $quiet = static function (string $line): void {
        };

        return array_replace_recursive([
            'go2mylink'  => [
                'settings'  => ['apiBaseUrl' => 'https://go2my.test/api/v1', 'apiKey' => 'g2ml_ItTestAb_' . str_repeat('k', 43), 'keyUnreadable' => false, 'timeout' => 2, 'shortLinkBase' => 'https://QRmy.Link', 'problem' => ''],
                'transport' => [self::class, 'go2mylink'],
                'logger'    => $quiet,
            ],
            'linkSafety' => [
                'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('r', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
                'transport' => [self::class, 'google'],
                'logger'    => $quiet,
            ],
            'siteCopy'    => 'live',
            'commandLine' => true,
        ], $extra);
    }
}
