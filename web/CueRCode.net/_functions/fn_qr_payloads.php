<?php
/**
 * ==============================================================================
 * 📦 CueRCode - QR Code Payload Builders
 * ==============================================================================
 *
 * Path: _functions/fn_qr_payloads.php
 *
 * Provides functions for building QR code data payloads (the actual content
 * encoded into the QR code) based on the QR code type selected by the user.
 *
 * The main dispatcher function buildQRPayload() looks up the QR code type
 * in tblQRCodeTypes and either uses the payloadTemplate column (simple
 * placeholder replacement) or delegates to a type-specific builder function
 * for complex payloads (vCard, iCalendar, Zoom, Wi-Fi, etc.).
 *
 * Supported QR code types (26 total):
 *   - url, text, email, phone, sms, whatsapp, zoom, geo, vcard, calendar,
 *     paypal, bitcoin, mp3, video, pdf, image, appstore, facebook, youtube,
 *     wifi, linkedin, facebook_messenger, instagram, rating, deeplink,
 *     gs1_product
 *
 * @package     CueRCode
 * @subpackage  QR Generation
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2
 * @see         https://www.php.net/manual/en/function.urlencode.php
 * @see         https://www.php.net/manual/en/function.rawurlencode.php
 * @see         https://datatracker.ietf.org/doc/html/rfc6350 vCard 3.0 specification
 * @see         https://datatracker.ietf.org/doc/html/rfc5545 iCalendar specification
 * @see         https://github.com/zxing/zxing/wiki/Barcode-Contents Wi-Fi / SMS / etc. formats
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilenameValue = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilenameValue = '';
}
if (basename($scriptFilenameValue) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// ==============================================================================
// 📦 buildQRPayload() - Main Payload Dispatcher
// ==============================================================================

/**
 * 📦 Build the QR code payload string for a given type and input data
 *
 * This is the main dispatcher function. It:
 *   1. Looks up the QR code type in tblQRCodeTypes by typeName
 *   2. If a payloadTemplate exists, performs {placeholder} replacement
 *   3. For complex types (vcard, calendar, zoom), delegates to specific builders
 *   4. Falls back to type-specific builder functions
 *
 * @param string $typeName  The QR code type name (e.g., 'url', 'vcard', 'wifi')
 * @param array  $inputData Associative array of user-provided input fields
 *
 * @return string The complete payload string to encode into the QR code
 *
 * @throws \InvalidArgumentException If the type is unknown or payload is empty
 *
 * @see https://www.php.net/manual/en/function.str-replace.php
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 *
 * @example
 *   // Simple URL payload
 *   $payload = buildQRPayload('url', ['url' => 'https://example.com']);
 *   // Returns: 'https://example.com'
 *
 *   // vCard payload
 *   $payload = buildQRPayload('vcard', [
 *       'first_name' => 'John',
 *       'last_name'  => 'Doe',
 *       'email'      => 'john@example.com',
 *   ]);
 *   // Returns: 'BEGIN:VCARD\nVERSION:3.0\n...'
 */
function buildQRPayload(string $typeName, array $inputData): string
{
    // 📌 Sanitise the type name to prevent injection
    // @see https://www.php.net/manual/en/function.strtolower.php
    $typeName = strtolower(trim($typeName));

    // ❌ Validate that a type name was provided
    if ($typeName === '') {
        throw new \InvalidArgumentException('QR code type name cannot be empty.');
    }

    // 🌐 Low 5 (#219): a web address cannot hold spaces; one that does makes a
    //    code that opens nothing.
    if ($typeName !== 'text' && isset($inputData['url']) && is_string($inputData['url'])
        && preg_match('/\s/u', trim($inputData['url'])) === 1
    ) {
        throw new \InvalidArgumentException('A web address cannot contain spaces. Check the address and try again.');
    }

    // ==================================================================
    // 🗄️ Look up the type in tblQRCodeTypes for its payloadTemplate
    // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    // ==================================================================
    $payloadTemplate = null;

    if (function_exists('dbQuery')) {
        try {
            $stmt = dbQuery(
                "SELECT `typeID`, `typeName`, `payloadTemplate` "
                . "FROM `tblQRCodeTypes` "
                . "WHERE LOWER(`typeName`) = ? "
                . "LIMIT 1",
                's',
                [$typeName]
            );

            $result = $stmt->get_result();
            $typeRow = $result->fetch_assoc();
            $stmt->close();

            if ($typeRow !== null && !empty($typeRow['payloadTemplate'])) {
                $payloadTemplate = $typeRow['payloadTemplate'];
            }
        } catch (\Throwable $e) {
            // ⚠️ Database lookup failed - continue with builder functions
            // The builder functions do not require a database record to exist.
            if (function_exists('logError')) {
                logError(
                    'warning',
                    'QR type lookup failed',
                    'Type: ' . $typeName . ' | ' . $e->getMessage()
                );
            }
        }
    }

    // ==================================================================
    // 🔄 Complex types that always require a dedicated builder function
    // These types generate multi-line structured payloads (vCard, iCalendar, etc.)
    // that cannot be adequately represented by simple template replacement.
    // ==================================================================
    // 🔗 dynamic_url (WP4c, #166) is here too: its text never comes from a
    //    template filled with typed-in details, even if a template were ever
    //    stored for it, so buildPayload_dynamic_url()'s checks always run.
    // 🧹 Low 5 (#219): email, phone, SMS, WhatsApp, PayPal and Bitcoin use
    //    their builders too. Filling the stored template left "?subject=&body="
    //    and "amount=" empty, kept the spaces in phone numbers and did not
    //    encode the text of an email.
    $complexTypes = ['vcard', 'calendar', 'zoom', 'wifi', 'dynamic_url', 'email', 'phone', 'sms', 'whatsapp', 'paypal', 'bitcoin'];

    if (in_array($typeName, $complexTypes, true)) {
        return buildPayloadByType($typeName, $inputData);
    }

    // ==================================================================
    // 📝 Template-based payload generation
    // If the database provides a payloadTemplate, replace {placeholders}
    // with the corresponding input data values.
    // @see https://www.php.net/manual/en/function.str-replace.php
    // ==================================================================
    if ($payloadTemplate !== null) {
        $payload = $payloadTemplate;

        // 🔄 Replace each {placeholder} with the corresponding input value
        foreach ($inputData as $key => $value) {
            // 📌 Ensure the value is a string for replacement
            if (is_string($value)) {
                $replacementValue = $value;
            } else {
                $replacementValue = (string) $value;
            }

            // 📌 Replace the {key} placeholder with the actual value
            $payload = str_replace('{' . $key . '}', $replacementValue, $payload);
        }

        // 🗑️ Remove any unreplaced placeholders (fields the user didn't provide)
        // @see https://www.php.net/manual/en/function.preg-replace.php
        $payload = preg_replace('/\{[a-zA-Z0-9_]+\}/', '', $payload);

        // 📌 Trim any excess whitespace from the final payload
        $payload = trim($payload);

        if ($payload !== '') {
            return $payload;
        }
    }

    // ==================================================================
    // 🔧 Fallback: use type-specific builder function
    // ==================================================================
    return buildPayloadByType($typeName, $inputData);
}

// ==============================================================================
// 🔧 buildPayloadByType() - Route to type-specific builder
// ==============================================================================

/**
 * 🔧 Route to the appropriate type-specific payload builder function
 *
 * Maps the type name to a buildPayload_{type}() function and calls it.
 * Throws an exception if no builder function exists for the given type.
 *
 * @param string $typeName  The QR code type name
 * @param array  $inputData The user-provided input data
 *
 * @return string The generated payload string
 *
 * @throws \InvalidArgumentException If no builder exists for the type
 *
 * @see https://www.php.net/manual/en/function.function-exists.php
 */
function buildPayloadByType(string $typeName, array $inputData): string
{
    // 📌 Construct the builder function name from the type
    // Convention: buildPayload_url, buildPayload_vcard, etc.
    $builderFunction = 'buildPayload_' . $typeName;

    // 📊 H1 (#219): a barcode type reaching the QR maker (bulk generate, a
    //    posted form) is answered in plain words, not as a missing builder.
    if (str_starts_with($typeName, 'barcode_')) {
        throw new \InvalidArgumentException(
            'This is a barcode type, not a QR code type. Barcodes are made one at a time: '
            . 'choose a barcode on the home page (this needs JavaScript), or use POST /api/v1/barcode.'
        );
    }

    // ✅ Check that the builder function exists
    // @see https://www.php.net/manual/en/function.function-exists.php
    if (function_exists($builderFunction)) {
        $payload = $builderFunction($inputData);

        // ❌ Validate that the builder returned a non-empty payload
        if (is_string($payload) && trim($payload) !== '') {
            return $payload;
        }

        throw new \InvalidArgumentException(
            'Payload builder for type "' . $typeName . '" returned an empty result. '
            . 'Ensure all required input fields are provided.'
        );
    }

    // ❌ No builder function found for this type
    throw new \InvalidArgumentException(
        'Unknown QR code type: "' . $typeName . '". '
        . 'No payload builder function "' . $builderFunction . '()" found.'
    );
}

// ==============================================================================
// 🌐 buildPayload_url() - URL payload
// ==============================================================================

/**
 * 🌐 Build a URL payload for QR code encoding
 *
 * Generates a simple URL string. Prepends 'https://' if no scheme is present
 * to ensure the QR code scanner recognises it as a web link.
 *
 * @param array $inputData Must contain 'url' key
 *
 * @return string The URL payload string
 *
 * @see https://www.php.net/manual/en/function.parse-url.php
 * @see https://datatracker.ietf.org/doc/html/rfc3986
 *
 * @example
 *   buildPayload_url(['url' => 'https://example.com']);
 *   // Returns: 'https://example.com'
 *
 *   buildPayload_url(['url' => 'example.com']);
 *   // Returns: 'https://example.com'
 */
function buildPayload_url(array $inputData): string
{
    // 📌 Extract the URL from input data
    if (isset($inputData['url'])) {
        $urlValue = $inputData['url'];
    } else {
        $urlValue = '';
    }
    $url = trim($urlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException('URL is required for URL-type QR codes.');
    }

    // 🔍 Check if the URL already has a scheme (http://, https://, ftp://, etc.)
    // If not, prepend 'https://' as the default secure scheme.
    // @see https://www.php.net/manual/en/function.parse-url.php
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);

    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
    }

    return $url;
}

// ==============================================================================
// 📝 buildPayload_text() - Plain text payload
// ==============================================================================

/**
 * 📝 Build a plain text payload for QR code encoding
 *
 * Encodes arbitrary text content into the QR code. No special formatting
 * is applied; the text is used as-is.
 *
 * @param array $inputData Must contain 'text' key
 *
 * @return string The text payload string
 *
 * @example
 *   buildPayload_text(['text' => 'Hello, World!']);
 *   // Returns: 'Hello, World!'
 */
function buildPayload_text(array $inputData): string
{
    // 📌 Extract the text from input data
    if (isset($inputData['text'])) {
        $text = $inputData['text'];
    } else {
        $text = '';
    }

    // ❌ Validate that text was provided
    if (trim($text) === '') {
        throw new \InvalidArgumentException('Text content is required for text-type QR codes.');
    }

    return $text;
}

// ==============================================================================
// 📧 buildPayload_email() - Email (mailto:) payload
// ==============================================================================

/**
 * 📧 Build a mailto: payload for QR code encoding
 *
 * Generates a mailto: URI with optional subject and body parameters.
 * Values are URL-encoded to handle special characters correctly.
 *
 * Format: mailto:{email}?subject={subject}&body={body}
 *
 * @param array $inputData Must contain 'email'; optional 'subject', 'body'
 *
 * @return string The mailto: URI string
 *
 * @see https://www.php.net/manual/en/function.rawurlencode.php
 * @see https://datatracker.ietf.org/doc/html/rfc6068 mailto: URI scheme
 *
 * @example
 *   buildPayload_email([
 *       'email'   => 'user@example.com',
 *       'subject' => 'Hello',
 *       'body'    => 'How are you?'
 *   ]);
 *   // Returns: 'mailto:user@example.com?subject=Hello&body=How%20are%20you%3F'
 */
function buildPayload_email(array $inputData): string
{
    // 📌 Extract email address (required)
    if (isset($inputData['email'])) {
        $emailValue = $inputData['email'];
    } else {
        $emailValue = '';
    }
    $email = trim($emailValue);

    // ❌ Validate that an email was provided
    if ($email === '') {
        throw new \InvalidArgumentException('Email address is required for email-type QR codes.');
    }

    // 📌 Build the mailto: URI
    // @see https://datatracker.ietf.org/doc/html/rfc6068
    $payload = 'mailto:' . $email;

    // 📌 Build query parameters for subject and body
    $queryParams = [];

    if (isset($inputData['subject'])) {
        $subject = $inputData['subject'];
    } else {
        $subject = '';
    }
    if (trim($subject) !== '') {
        // 📌 URL-encode the subject line for safe URI inclusion
        // @see https://www.php.net/manual/en/function.rawurlencode.php
        $queryParams[] = 'subject=' . rawurlencode($subject);
    }

    if (isset($inputData['body'])) {
        $body = $inputData['body'];
    } else {
        $body = '';
    }
    if (trim($body) !== '') {
        // 📌 URL-encode the body text
        $queryParams[] = 'body=' . rawurlencode($body);
    }

    // 📌 Append query parameters if any exist
    if (!empty($queryParams)) {
        $payload .= '?' . implode('&', $queryParams);
    }

    return $payload;
}

// ==============================================================================
// 📞 buildPayload_phone() - Phone (tel:) payload
// ==============================================================================

/**
 * 📞 Build a tel: payload for QR code encoding
 *
 * Generates a tel: URI for phone number dialling. The phone number is
 * cleaned to remove formatting characters (spaces, hyphens, parentheses)
 * while preserving the leading + for international format.
 *
 * Format: tel:{phone_number}
 *
 * @param array $inputData Must contain 'phone' key
 *
 * @return string The tel: URI string
 *
 * @see https://datatracker.ietf.org/doc/html/rfc3966 tel: URI scheme
 *
 * @example
 *   buildPayload_phone(['phone' => '+44 20 1234 5678']);
 *   // Returns: 'tel:+442012345678'
 */
function buildPayload_phone(array $inputData): string
{
    // 📌 Extract the phone number (required)
    if (isset($inputData['phone'])) {
        $phoneValue = $inputData['phone'];
    } else {
        $phoneValue = '';
    }
    $phone = trim($phoneValue);

    // ❌ Validate that a phone number was provided
    if ($phone === '') {
        throw new \InvalidArgumentException('Phone number is required for phone-type QR codes.');
    }

    // 📌 Clean the phone number: keep digits and leading +
    // Remove spaces, hyphens, parentheses, and dots for a clean tel: URI.
    // @see https://www.php.net/manual/en/function.preg-replace.php
    $cleanPhone = preg_replace('/[^0-9+]/', '', $phone);

    return 'tel:' . $cleanPhone;
}

// ==============================================================================
// 💬 buildPayload_sms() - SMS payload
// ==============================================================================

/**
 * 💬 Build an SMS payload for QR code encoding
 *
 * Generates an smsto: URI for sending SMS messages. The format follows
 * the commonly supported convention used by most QR code scanners.
 *
 * Format: smsto:{phone}:{message}
 *
 * @param array $inputData Must contain 'phone'; optional 'message'
 *
 * @return string The smsto: URI string
 *
 * @see https://github.com/zxing/zxing/wiki/Barcode-Contents#sms SMS QR format
 *
 * @example
 *   buildPayload_sms(['phone' => '+1234567890', 'message' => 'Hello!']);
 *   // Returns: 'smsto:+1234567890:Hello!'
 */
function buildPayload_sms(array $inputData): string
{
    // 📌 Extract the phone number (required)
    if (isset($inputData['phone'])) {
        $smsPhoneValue = $inputData['phone'];
    } else {
        $smsPhoneValue = '';
    }
    $phone = trim($smsPhoneValue);

    // ❌ Validate that a phone number was provided
    if ($phone === '') {
        throw new \InvalidArgumentException('Phone number is required for SMS-type QR codes.');
    }

    // 📌 Clean the phone number: keep digits and leading +
    // @see https://www.php.net/manual/en/function.preg-replace.php
    $cleanPhone = preg_replace('/[^0-9+]/', '', $phone);

    // 📌 Build the smsto: URI
    $payload = 'smsto:' . $cleanPhone;

    // 📌 Append the message if provided
    if (isset($inputData['message'])) {
        $message = $inputData['message'];
    } else {
        $message = '';
    }
    if (trim($message) !== '') {
        $payload .= ':' . $message;
    }

    return $payload;
}

// ==============================================================================
// 📱 buildPayload_whatsapp() - WhatsApp payload
// ==============================================================================

/**
 * 📱 Build a WhatsApp deep-link payload for QR code encoding
 *
 * Generates a WhatsApp API URL that opens a chat with the specified phone
 * number and optional pre-filled message. Uses the wa.me short URL format
 * which is supported across all platforms.
 *
 * Format: https://wa.me/{phone}?text={message}
 *
 * @param array $inputData Must contain 'phone'; optional 'message'
 *
 * @return string The WhatsApp URL string
 *
 * @see https://faq.whatsapp.com/5913398998672934 WhatsApp Click to Chat
 *
 * @example
 *   buildPayload_whatsapp(['phone' => '+1234567890', 'message' => 'Hi there!']);
 *   // Returns: 'https://wa.me/1234567890?text=Hi%20there%21'
 */
function buildPayload_whatsapp(array $inputData): string
{
    // 📌 Extract the phone number (required)
    if (isset($inputData['phone'])) {
        $waPhoneValue = $inputData['phone'];
    } else {
        $waPhoneValue = '';
    }
    $phone = trim($waPhoneValue);

    // ❌ Validate that a phone number was provided
    if ($phone === '') {
        throw new \InvalidArgumentException('Phone number is required for WhatsApp-type QR codes.');
    }

    // 📌 Clean the phone number: digits only (wa.me does not use the + prefix)
    // @see https://www.php.net/manual/en/function.preg-replace.php
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);

    // 📌 Build the WhatsApp URL
    $payload = 'https://wa.me/' . $cleanPhone;

    // 📌 Append pre-filled message if provided
    // @see https://www.php.net/manual/en/function.rawurlencode.php
    if (isset($inputData['message'])) {
        $message = $inputData['message'];
    } else {
        $message = '';
    }
    if (trim($message) !== '') {
        $payload .= '?text=' . rawurlencode($message);
    }

    return $payload;
}

// ==============================================================================
// 🎥 buildPayload_zoom() - Zoom meeting payload
// ==============================================================================

/**
 * 🎥 Build a Zoom meeting payload for QR code encoding
 *
 * If a full meeting_url is provided, uses that directly. Otherwise,
 * constructs a zoommtg:// deep-link URL from the meeting_id and optional
 * password, which opens the Zoom app directly.
 *
 * Formats:
 *   - URL mode: https://zoom.us/j/{meeting_id}?pwd={password}
 *   - Deep link: zoommtg://zoom.us/join?confno={meeting_id}&pwd={password}
 *
 * @param array $inputData May contain 'meeting_url', 'meeting_id', 'password'
 *
 * @return string The Zoom meeting URL or deep link
 *
 * @see https://developers.zoom.us/docs/meeting-sdk/ Zoom meeting URL format
 *
 * @example
 *   // Using a direct URL
 *   buildPayload_zoom(['meeting_url' => 'https://zoom.us/j/123456789']);
 *   // Returns: 'https://zoom.us/j/123456789'
 *
 *   // Using meeting ID and password
 *   buildPayload_zoom(['meeting_id' => '123456789', 'password' => 'abc123']);
 *   // Returns: 'zoommtg://zoom.us/join?confno=123456789&pwd=abc123'
 */
function buildPayload_zoom(array $inputData): string
{
    // 📌 Option 1: If a full meeting URL is provided, use it directly
    if (isset($inputData['meeting_url'])) {
        $meetingUrlValue = $inputData['meeting_url'];
    } else {
        $meetingUrlValue = '';
    }
    $meetingUrl = trim($meetingUrlValue);

    if ($meetingUrl !== '') {
        // 🔍 Ensure the URL has a scheme
        // @see https://www.php.net/manual/en/function.parse-url.php
        $parsedScheme = parse_url($meetingUrl, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $meetingUrl = 'https://' . $meetingUrl;
        }
        return $meetingUrl;
    }

    // 📌 Option 2: Construct zoommtg:// deep link from meeting ID
    if (isset($inputData['meeting_id'])) {
        $meetingIdValue = $inputData['meeting_id'];
    } else {
        $meetingIdValue = '';
    }
    $meetingId = trim($meetingIdValue);

    // ❌ Validate that at least a meeting URL or meeting ID was provided
    if ($meetingId === '') {
        throw new \InvalidArgumentException(
            'Either a meeting URL or meeting ID is required for Zoom-type QR codes.'
        );
    }

    // 📌 Clean the meeting ID: digits only
    // @see https://www.php.net/manual/en/function.preg-replace.php
    $cleanMeetingId = preg_replace('/[^0-9]/', '', $meetingId);

    // 📌 Build the zoommtg:// deep link
    // This format opens the Zoom app directly on mobile and desktop.
    $payload = 'zoommtg://zoom.us/join?confno=' . rawurlencode($cleanMeetingId);

    // 📌 Append password if provided
    // @see https://www.php.net/manual/en/function.rawurlencode.php
    if (isset($inputData['password'])) {
        $password = $inputData['password'];
    } else {
        $password = '';
    }
    if (trim($password) !== '') {
        $payload .= '&pwd=' . rawurlencode($password);
    }

    return $payload;
}

// ==============================================================================
// 📍 buildPayload_geo() - Geographic coordinates payload
// ==============================================================================

/**
 * 📍 Build a geo: URI payload for QR code encoding
 *
 * Generates a geo: URI that opens the device's map application at the
 * specified latitude and longitude coordinates.
 *
 * Format: geo:{latitude},{longitude}
 *
 * @param array $inputData Must contain 'latitude' and 'longitude'
 *
 * @return string The geo: URI string
 *
 * @see https://datatracker.ietf.org/doc/html/rfc5870 geo: URI scheme
 *
 * @example
 *   buildPayload_geo(['latitude' => '51.5074', 'longitude' => '-0.1278']);
 *   // Returns: 'geo:51.5074,-0.1278'
 */
function buildPayload_geo(array $inputData): string
{
    // 📌 Extract latitude and longitude (both required)
    if (isset($inputData['latitude'])) {
        $latitudeValue = $inputData['latitude'];
    } else {
        $latitudeValue = '';
    }
    $latitude = trim($latitudeValue);

    if (isset($inputData['longitude'])) {
        $longitudeValue = $inputData['longitude'];
    } else {
        $longitudeValue = '';
    }
    $longitude = trim($longitudeValue);

    // ❌ Validate that both coordinates are provided
    if ($latitude === '' || $longitude === '') {
        throw new \InvalidArgumentException(
            'Both latitude and longitude are required for geo-type QR codes.'
        );
    }

    // 📌 Validate that coordinates are numeric
    // @see https://www.php.net/manual/en/function.is-numeric.php
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        throw new \InvalidArgumentException(
            'Latitude and longitude must be valid numeric values.'
        );
    }

    // 📌 Build the geo: URI
    // @see https://datatracker.ietf.org/doc/html/rfc5870
    return 'geo:' . $latitude . ',' . $longitude;
}

// ==============================================================================
// 👤 buildPayload_vcard() - vCard 3.0 payload
// ==============================================================================

/**
 * 👤 Build a vCard 3.0 / 4.0 payload for QR code encoding
 *
 * Generates a complete vCard contact card that can be scanned and imported
 * into the device's contacts app. Includes name, organisation, title, phone
 * numbers, email, URL, address, and notes.
 *
 * The optional 'version' field selects the vCard version:
 *   - '3.0' (default, RFC 2426): uppercase TYPE tokens (TEL;TYPE=WORK). Output
 *      is byte-for-byte identical to the historical 3.0 output for back-compat.
 *   - '4.0' (RFC 6350): emits VERSION:4.0 with lowercase TYPE tokens
 *      (TEL;TYPE=work) as the 4.0 spec prescribes.
 * vCard 3.0 remains the default for maximum compatibility across QR code
 * scanner apps on both iOS and Android.
 *
 * @param array $inputData Contact fields (all optional except first_name or last_name):
 *   - first_name, last_name, organisation, title
 *   - phone_work, phone_cell, email, url
 *   - street, city, state, zip, country
 *   - note
 *
 * 🔁 Seed/form-field aliases (the vcard formFieldsJSON in seed_data.sql uses
 *    these shorter names) are also accepted, so a vCard built from the actual
 *    rendered form emits TEL/URL/NOTE/ADR correctly:
 *   - phone    → phone_work
 *   - mobile   → phone_cell
 *   - website  → url
 *   - postcode → zip (also postal_code)
 *   - notes    → note
 *   The canonical/legacy name is preferred when both are supplied.
 *
 * @return string The complete vCard 3.0 payload string
 *
 * @see https://datatracker.ietf.org/doc/html/rfc2426 vCard 3.0 specification
 * @see https://www.php.net/manual/en/function.implode.php
 *
 * @example
 *   buildPayload_vcard([
 *       'first_name'   => 'John',
 *       'last_name'    => 'Doe',
 *       'organisation' => 'ACME Corp',
 *       'email'        => 'john@acme.com',
 *       'phone_cell'   => '+1-555-123-4567',
 *   ]);
 *   // Returns a multi-line vCard 3.0 string
 */
function buildPayload_vcard(array $inputData): string
{
    // 📌 Extract contact fields with defaults
    if (isset($inputData['first_name'])) {
        $firstNameValue = $inputData['first_name'];
    } else {
        $firstNameValue = '';
    }
    $firstName = trim($firstNameValue);

    if (isset($inputData['last_name'])) {
        $lastNameValue = $inputData['last_name'];
    } else {
        $lastNameValue = '';
    }
    $lastName = trim($lastNameValue);

    if (isset($inputData['organisation'])) {
        $organisationValue = $inputData['organisation'];
    } elseif (isset($inputData['organization'])) {
        $organisationValue = $inputData['organization'];
    } else {
        $organisationValue = '';
    }
    $organisation = trim($organisationValue);

    if (isset($inputData['title'])) {
        $titleValue = $inputData['title'];
    } else {
        $titleValue = '';
    }
    $title = trim($titleValue);

    // 🔁 'phone' is the seed/form field name; 'phone_work' is the legacy name.
    //    Prefer the legacy name when both are provided.
    if (isset($inputData['phone_work'])) {
        $phoneWorkValue = $inputData['phone_work'];
    } elseif (isset($inputData['phone'])) {
        $phoneWorkValue = $inputData['phone'];
    } else {
        $phoneWorkValue = '';
    }
    $phoneWork = trim($phoneWorkValue);

    // 🔁 'mobile' is the seed/form field name; 'phone_cell' is the legacy name.
    if (isset($inputData['phone_cell'])) {
        $phoneCellValue = $inputData['phone_cell'];
    } elseif (isset($inputData['mobile'])) {
        $phoneCellValue = $inputData['mobile'];
    } else {
        $phoneCellValue = '';
    }
    $phoneCell = trim($phoneCellValue);

    if (isset($inputData['email'])) {
        $vcardEmailValue = $inputData['email'];
    } else {
        $vcardEmailValue = '';
    }
    $email = trim($vcardEmailValue);

    // 🔁 'website' is the seed/form field name; 'url' is the legacy name.
    if (isset($inputData['url'])) {
        $vcardUrlValue = $inputData['url'];
    } elseif (isset($inputData['website'])) {
        $vcardUrlValue = $inputData['website'];
    } else {
        $vcardUrlValue = '';
    }
    $url = trim($vcardUrlValue);

    if (isset($inputData['street'])) {
        $streetValue = $inputData['street'];
    } else {
        $streetValue = '';
    }
    $street = trim($streetValue);

    if (isset($inputData['city'])) {
        $cityValue = $inputData['city'];
    } else {
        $cityValue = '';
    }
    $city = trim($cityValue);

    if (isset($inputData['state'])) {
        $stateValue = $inputData['state'];
    } else {
        $stateValue = '';
    }
    $state = trim($stateValue);

    // 🔁 'postcode' is the seed/form field name; 'zip'/'postal_code' are legacy.
    if (isset($inputData['zip'])) {
        $zipValue = $inputData['zip'];
    } elseif (isset($inputData['postal_code'])) {
        $zipValue = $inputData['postal_code'];
    } elseif (isset($inputData['postcode'])) {
        $zipValue = $inputData['postcode'];
    } else {
        $zipValue = '';
    }
    $zip = trim($zipValue);

    if (isset($inputData['country'])) {
        $countryValue = $inputData['country'];
    } else {
        $countryValue = '';
    }
    $country = trim($countryValue);

    // 🔁 'notes' is the seed/form field name; 'note' is the legacy name.
    if (isset($inputData['note'])) {
        $noteValue = $inputData['note'];
    } elseif (isset($inputData['notes'])) {
        $noteValue = $inputData['notes'];
    } else {
        $noteValue = '';
    }
    $note = trim($noteValue);

    // 🔢 'version' is an optional select; default '3.0' for full back-compat.
    //    Only '3.0' and '4.0' are accepted — anything else is rejected so a
    //    malformed VERSION line can never reach a scanner.
    // @see https://datatracker.ietf.org/doc/html/rfc6350 vCard 4.0 specification
    if (isset($inputData['version'])) {
        $versionValue = $inputData['version'];
    } else {
        $versionValue = '3.0';
    }
    $version = trim((string) $versionValue);
    if ($version === '') {
        $version = '3.0';
    }
    if ($version !== '3.0' && $version !== '4.0') {
        throw new \InvalidArgumentException(
            'Invalid vCard version: "' . $version . '". Supported versions are 3.0 and 4.0.'
        );
    }
    $isV4 = ($version === '4.0');

    // ❌ Validate that at least a first name or last name is provided
    if ($firstName === '' && $lastName === '') {
        throw new \InvalidArgumentException(
            'At least a first name or last name is required for vCard-type QR codes.'
        );
    }

    // 📌 Build the full display name (FN property)
    // @see https://datatracker.ietf.org/doc/html/rfc2426#section-3.1.1
    $fullName = trim($firstName . ' ' . $lastName);

    // ==================================================================
    // 📋 Construct the vCard payload
    // Each property is on its own line, separated by \n (line feed).
    // vCard uses CRLF per spec, but \n is widely compatible with scanners.
    //
    // Two property TYPE syntaxes are emitted depending on $version:
    //   - 3.0 (RFC 2426): uppercase tokens, e.g. TEL;TYPE=WORK / ADR;TYPE=WORK
    //   - 4.0 (RFC 6350): lowercase tokens, e.g. TEL;TYPE=work / ADR;TYPE=work
    // The 3.0 branch is byte-for-byte identical to the historical output.
    // @see https://datatracker.ietf.org/doc/html/rfc2426 (vCard 3.0)
    // @see https://datatracker.ietf.org/doc/html/rfc6350 (vCard 4.0)
    // ==================================================================
    // 📌 vCard 4.0 uses lowercase TYPE tokens; 3.0 uses uppercase.
    if ($isV4) {
        $typeWork = 'work';
        $typeCell = 'cell';
    } else {
        $typeWork = 'WORK';
        $typeCell = 'CELL';
    }

    $lines = [];

    // 📌 vCard header - mandatory
    $lines[] = 'BEGIN:VCARD';
    $lines[] = 'VERSION:' . $version;

    // 📌 N property: structured name (Last;First;Middle;Prefix;Suffix)
    // @see https://datatracker.ietf.org/doc/html/rfc2426#section-3.1.2
    $lines[] = 'N:' . vcardEscape($lastName) . ';' . vcardEscape($firstName) . ';;;';

    // 📌 FN property: formatted (display) name - mandatory in vCard 3.0 and 4.0
    // @see https://datatracker.ietf.org/doc/html/rfc2426#section-3.1.1
    $lines[] = 'FN:' . vcardEscape($fullName);

    // 📌 ORG property: organisation name
    if ($organisation !== '') {
        $lines[] = 'ORG:' . vcardEscape($organisation);
    }

    // 📌 TITLE property: job title
    if ($title !== '') {
        $lines[] = 'TITLE:' . vcardEscape($title);
    }

    // 📌 TEL property: work phone number
    // TYPE=WORK (3.0) / TYPE=work (4.0) indicates a work number
    if ($phoneWork !== '') {
        $lines[] = 'TEL;TYPE=' . $typeWork . ':' . vcardEscape($phoneWork);
    }

    // 📌 TEL property: cell/mobile phone number
    // TYPE=CELL (3.0) / TYPE=cell (4.0) indicates a mobile number
    if ($phoneCell !== '') {
        $lines[] = 'TEL;TYPE=' . $typeCell . ':' . vcardEscape($phoneCell);
    }

    // 📌 EMAIL property: email address
    if ($email !== '') {
        $lines[] = 'EMAIL:' . vcardEscape($email);
    }

    // 📌 URL property: website
    if ($url !== '') {
        $lines[] = 'URL:' . vcardEscape($url);
    }

    // 📌 ADR property: structured address (PO Box;Extended;Street;City;State;ZIP;Country)
    // TYPE=WORK (3.0) / TYPE=work (4.0) indicates a work address
    // @see https://datatracker.ietf.org/doc/html/rfc2426#section-3.2.1
    if ($street !== '' || $city !== '' || $state !== '' || $zip !== '' || $country !== '') {
        $lines[] = 'ADR;TYPE=' . $typeWork . ':;;'
            . vcardEscape($street) . ';'
            . vcardEscape($city) . ';'
            . vcardEscape($state) . ';'
            . vcardEscape($zip) . ';'
            . vcardEscape($country);
    }

    // 📌 NOTE property: additional notes
    if ($note !== '') {
        $lines[] = 'NOTE:' . vcardEscape($note);
    }

    // 📌 vCard footer - mandatory
    $lines[] = 'END:VCARD';

    // 📌 Join lines with newline character
    // @see https://www.php.net/manual/en/function.implode.php
    return implode("\n", $lines);
}

// ==============================================================================
// 🔧 vcardEscape() - Escape special characters in vCard values
// ==============================================================================

/**
 * 🔧 Escape special characters in vCard property values
 *
 * vCard 3.0 requires that certain characters be escaped with a backslash:
 *   - Backslash (\) -> \\
 *   - Semicolon (;) -> \;
 *   - Comma (,) -> \,
 *   - Newline -> \n
 *
 * @param string $value The raw value to escape
 *
 * @return string The escaped value safe for vCard inclusion
 *
 * @see https://datatracker.ietf.org/doc/html/rfc2426#section-2.4.2
 * @see https://www.php.net/manual/en/function.str-replace.php
 */
function vcardEscape(string $value): string
{
    // 📌 Order matters: escape backslash first to prevent double-escaping
    // @see https://www.php.net/manual/en/function.str-replace.php
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace(';', '\\;', $value);
    $value = str_replace(',', '\\,', $value);
    $value = str_replace("\n", '\\n', $value);
    $value = str_replace("\r", '', $value);

    return $value;
}

// ==============================================================================
// 📅 buildPayload_calendar() - iCalendar VEVENT payload
// ==============================================================================

/**
 * 📅 Build an iCalendar VEVENT payload for QR code encoding
 *
 * Generates a VCALENDAR/VEVENT payload that can be scanned to add an
 * event to the device's calendar app. Follows the iCalendar specification
 * (RFC 5545).
 *
 * Date/time values should be provided in ISO 8601 format (e.g., 2026-03-15T10:00:00)
 * and are converted to iCalendar format (YYYYMMDDTHHmmss).
 *
 * 🕒 Timezone handling (B-007):
 *   - WITHOUT a 'tz' field (default, back-compatible): DTSTART/DTEND are emitted
 *     as bare "floating" local date-times (YYYYMMDDTHHmmss, no TZID, no Z) and
 *     the wall-clock is interpreted via strtotime() in the process default
 *     timezone — byte-for-byte identical to the historical output.
 *   - WITH an optional 'tz' field (an IANA timezone name, e.g. "Europe/London"
 *     or "America/New_York"): the supplied wall-clock times are interpreted in
 *     THAT zone, DTSTART/DTEND are tagged ";TZID=<tz>", and a minimal RFC 5545
 *     VTIMEZONE component (a single STANDARD subcomponent carrying the zone's
 *     UTC offset at the event instant) is emitted before the VEVENT so the
 *     ";TZID=" reference resolves. An unknown IANA name throws.
 *
 * @param array $inputData Required: 'title', 'start_date';
 *                         Optional: 'end_date', 'location', 'description', 'tz'
 *                         ('timezone' is accepted as an alias for 'tz')
 *
 * @return string The iCalendar VEVENT payload string
 *
 * @see https://datatracker.ietf.org/doc/html/rfc5545 iCalendar specification
 * @see https://datatracker.ietf.org/doc/html/rfc5545#section-3.6.5 VTIMEZONE
 * @see https://www.php.net/manual/en/class.datetimezone.php
 * @see https://www.php.net/manual/en/function.date.php
 * @see https://www.php.net/manual/en/function.strtotime.php
 *
 * @example
 *   buildPayload_calendar([
 *       'title'       => 'Team Meeting',
 *       'start_date'  => '2026-03-15T10:00:00',
 *       'end_date'    => '2026-03-15T11:00:00',
 *       'location'    => 'Conference Room A',
 *       'description' => 'Weekly team sync',
 *       'tz'          => 'Europe/London',
 *   ]);
 */
function buildPayload_calendar(array $inputData): string
{
    // 📌 Extract event fields
    if (isset($inputData['title'])) {
        $calTitleValue = $inputData['title'];
    } elseif (isset($inputData['summary'])) {
        $calTitleValue = $inputData['summary'];
    } else {
        $calTitleValue = '';
    }
    $title = trim($calTitleValue);

    if (isset($inputData['start_date'])) {
        $startDateValue = $inputData['start_date'];
    } elseif (isset($inputData['start'])) {
        $startDateValue = $inputData['start'];
    } else {
        $startDateValue = '';
    }
    $startDate = trim($startDateValue);

    if (isset($inputData['end_date'])) {
        $endDateValue = $inputData['end_date'];
    } elseif (isset($inputData['end'])) {
        $endDateValue = $inputData['end'];
    } else {
        $endDateValue = '';
    }
    $endDate = trim($endDateValue);

    if (isset($inputData['location'])) {
        $locationValue = $inputData['location'];
    } else {
        $locationValue = '';
    }
    $location = trim($locationValue);

    if (isset($inputData['description'])) {
        $descriptionValue = $inputData['description'];
    } else {
        $descriptionValue = '';
    }
    $description = trim($descriptionValue);

    // 🕒 B-007: optional IANA timezone name. 'tz' is the canonical field name;
    //    'timezone' is accepted as a friendly alias. Absent/empty → the historical
    //    floating-local-time behaviour is preserved exactly (no TZID, no VTIMEZONE).
    if (isset($inputData['tz'])) {
        $tzValue = $inputData['tz'];
    } elseif (isset($inputData['timezone'])) {
        $tzValue = $inputData['timezone'];
    } else {
        $tzValue = '';
    }
    $tz = trim((string) $tzValue);

    // ❌ Validate required fields
    if ($title === '') {
        throw new \InvalidArgumentException('Event title is required for calendar-type QR codes.');
    }

    if ($startDate === '') {
        throw new \InvalidArgumentException('Start date is required for calendar-type QR codes.');
    }

    // ==================================================================
    // 🕒 B-007: timezone-aware path
    // When a 'tz' is supplied, interpret the wall-clock start/end IN that zone,
    // tag DTSTART/DTEND with ";TZID=<tz>", and emit a minimal VTIMEZONE so the
    // reference resolves per RFC 5545. The default (no-tz) path below is left
    // byte-for-byte unchanged for back-compat.
    // @see https://www.php.net/manual/en/class.datetimezone.php
    // @see https://datatracker.ietf.org/doc/html/rfc5545#section-3.6.5
    // ==================================================================
    if ($tz !== '') {
        // ✅ Validate the IANA timezone name. DateTimeZone throws on an unknown
        //    identifier; we re-wrap it as an InvalidArgumentException for parity
        //    with the other validation failures in this builder.
        try {
            $timezone = new \DateTimeZone($tz);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(
                'Invalid timezone: "' . $tz . '". Use an IANA timezone name (e.g., Europe/London).'
            );
        }

        // 📌 Interpret the supplied wall-clock times AS LOCAL TIMES in $tz.
        try {
            $startDt = new \DateTime($startDate, $timezone);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(
                'Invalid start date format: "' . $startDate . '". Use ISO 8601 format (e.g., 2026-03-15T10:00:00).'
            );
        }

        if ($endDate !== '') {
            try {
                $endDt = new \DateTime($endDate, $timezone);
            } catch (\Exception $e) {
                throw new \InvalidArgumentException(
                    'Invalid end date format: "' . $endDate . '". Use ISO 8601 format.'
                );
            }
        } else {
            // 📌 Default: event lasts 1 hour (clone so the start instant is intact).
            $endDt = clone $startDt;
            $endDt->modify('+1 hour');
        }

        // 📌 Local (zone-relative) iCalendar date-times — NO trailing 'Z': the
        //    ";TZID=" parameter supplies the zone, per RFC 5545 §3.3.5.
        $icalStart = $startDt->format('Ymd\THis');
        $icalEnd   = $endDt->format('Ymd\THis');

        // 📌 Build the minimal VTIMEZONE block for $tz using the UTC offset that
        //    is effective at the event's start instant. A single STANDARD
        //    subcomponent is the minimal RFC-5545-valid form: it carries the
        //    offset the ";TZID=" reference needs to resolve.
        $vtimezoneLines = buildICalVTimezone($timezone, $startDt);

        // ==================================================================
        // 📋 Assemble the iCalendar payload (timezone-aware)
        // ==================================================================
        $lines = [];
        $lines[] = 'BEGIN:VCALENDAR';
        $lines[] = 'VERSION:2.0';
        $lines[] = 'PRODID:-//CueRCode//QR Code Generator//EN';

        // 📌 VTIMEZONE precedes the VEVENT so the ";TZID=" reference resolves.
        foreach ($vtimezoneLines as $vtzLine) {
            $lines[] = $vtzLine;
        }

        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'DTSTART;TZID=' . $tz . ':' . $icalStart;
        $lines[] = 'DTEND;TZID=' . $tz . ':' . $icalEnd;
        $lines[] = 'SUMMARY:' . icalEscape($title);

        if ($location !== '') {
            $lines[] = 'LOCATION:' . icalEscape($location);
        }

        if ($description !== '') {
            $lines[] = 'DESCRIPTION:' . icalEscape($description);
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        // 📌 Join lines with CRLF (as required by RFC 5545)
        return implode("\r\n", $lines);
    }

    // ==================================================================
    // 🕒 Default (no-tz) path — UNCHANGED historical behaviour
    // ==================================================================
    // 📌 Convert date strings to iCalendar format (YYYYMMDDTHHmmss)
    // @see https://www.php.net/manual/en/function.strtotime.php
    // @see https://www.php.net/manual/en/function.date.php
    $startTimestamp = strtotime($startDate);

    if ($startTimestamp === false) {
        throw new \InvalidArgumentException(
            'Invalid start date format: "' . $startDate . '". Use ISO 8601 format (e.g., 2026-03-15T10:00:00).'
        );
    }

    // 📌 Format start date/time for iCalendar
    $icalStart = date('Ymd\THis', $startTimestamp);

    // 📌 Format end date/time (defaults to 1 hour after start if not provided)
    if ($endDate !== '') {
        $endTimestamp = strtotime($endDate);
        if ($endTimestamp === false) {
            throw new \InvalidArgumentException(
                'Invalid end date format: "' . $endDate . '". Use ISO 8601 format.'
            );
        }
        $icalEnd = date('Ymd\THis', $endTimestamp);
    } else {
        // 📌 Default: event lasts 1 hour
        $icalEnd = date('Ymd\THis', $startTimestamp + 3600);
    }

    // ==================================================================
    // 📋 Construct the iCalendar payload
    // @see https://datatracker.ietf.org/doc/html/rfc5545
    // ==================================================================
    $lines = [];

    // 📌 VCALENDAR header
    $lines[] = 'BEGIN:VCALENDAR';
    $lines[] = 'VERSION:2.0';
    $lines[] = 'PRODID:-//CueRCode//QR Code Generator//EN';

    // 📌 VEVENT block
    $lines[] = 'BEGIN:VEVENT';
    $lines[] = 'DTSTART:' . $icalStart;
    $lines[] = 'DTEND:' . $icalEnd;
    $lines[] = 'SUMMARY:' . icalEscape($title);

    if ($location !== '') {
        $lines[] = 'LOCATION:' . icalEscape($location);
    }

    if ($description !== '') {
        $lines[] = 'DESCRIPTION:' . icalEscape($description);
    }

    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';

    // 📌 Join lines with CRLF (as required by RFC 5545)
    return implode("\r\n", $lines);
}

// ==============================================================================
// 🕒 buildICalVTimezone() - Minimal RFC 5545 VTIMEZONE component
// ==============================================================================

/**
 * 🕒 Build a minimal RFC 5545 VTIMEZONE component for a given IANA timezone
 *
 * Produces a single-subcomponent VTIMEZONE block carrying the UTC offset that
 * is effective at the supplied reference instant. This is the minimal valid
 * form that lets a ";TZID=<tz>" date-time reference resolve in a scanning
 * calendar app: it pins the named zone to a concrete offset.
 *
 * The subcomponent is labelled DAYLIGHT when the reference instant is in DST
 * for the zone, otherwise STANDARD (RFC 5545 requires at least one STANDARD or
 * DAYLIGHT subcomponent). TZOFFSETFROM/TZOFFSETTO are both set to the effective
 * offset (no transition is modelled — this is a deliberately minimal block, not
 * a full historical transition table).
 *
 * @param \DateTimeZone $timezone The validated IANA timezone
 * @param \DateTime     $reference The instant whose offset/DST state to capture
 *
 * @return array<int,string> The VTIMEZONE component lines (BEGIN…END inclusive)
 *
 * @see https://datatracker.ietf.org/doc/html/rfc5545#section-3.6.5
 * @see https://www.php.net/manual/en/datetimezone.gettransitions.php
 * @see https://www.php.net/manual/en/datetime.format.php
 */
function buildICalVTimezone(\DateTimeZone $timezone, \DateTime $reference): array
{
    // 📌 UTC offset (seconds) effective at the reference instant.
    $offsetSeconds = $timezone->getOffset($reference);

    // 📌 Format the offset as the RFC 5545 ±HHMM(SS) UTC-offset value.
    if ($offsetSeconds < 0) {
        $sign = '-';
    } else {
        $sign = '+';
    }
    $absSeconds = abs($offsetSeconds);
    $offHours   = intdiv($absSeconds, 3600);
    $offMinutes = intdiv($absSeconds % 3600, 60);
    $offSecs    = $absSeconds % 60;

    $utcOffset = $sign
        . str_pad((string) $offHours, 2, '0', STR_PAD_LEFT)
        . str_pad((string) $offMinutes, 2, '0', STR_PAD_LEFT);
    // 📌 Include seconds only when the zone's offset has a non-zero seconds part
    //    (rare historical zones); keeps the common ±HHMM form otherwise.
    if ($offSecs !== 0) {
        $utcOffset .= str_pad((string) $offSecs, 2, '0', STR_PAD_LEFT);
    }

    // 📌 DST state at the reference instant decides STANDARD vs DAYLIGHT.
    if ($reference->format('I') === '1') {
        $subComponent = 'DAYLIGHT';
    } else {
        $subComponent = 'STANDARD';
    }

    // 📌 Human-readable abbreviation for the zone at the reference instant
    //    (e.g. GMT, BST, EST). icalEscape() guards against any stray separators.
    $tzName = icalEscape($reference->format('T'));

    // 📌 DTSTART inside a VTIMEZONE subcomponent is a LOCAL date-time (no TZID,
    //    no Z) marking when this offset rule begins to apply. For a minimal,
    //    single-offset block we anchor it at the reference instant's local time.
    $subDtStart = $reference->format('Ymd\THis');

    $lines = [];
    $lines[] = 'BEGIN:VTIMEZONE';
    $lines[] = 'TZID:' . $timezone->getName();
    $lines[] = 'BEGIN:' . $subComponent;
    $lines[] = 'DTSTART:' . $subDtStart;
    $lines[] = 'TZOFFSETFROM:' . $utcOffset;
    $lines[] = 'TZOFFSETTO:' . $utcOffset;
    $lines[] = 'TZNAME:' . $tzName;
    $lines[] = 'END:' . $subComponent;
    $lines[] = 'END:VTIMEZONE';

    return $lines;
}

// ==============================================================================
// 🔧 icalEscape() - Escape special characters in iCalendar values
// ==============================================================================

/**
 * 🔧 Escape special characters in iCalendar property values
 *
 * iCalendar requires that certain characters be escaped:
 *   - Backslash (\) -> \\
 *   - Semicolon (;) -> \;
 *   - Comma (,) -> \,
 *   - Newline -> \n
 *
 * @param string $value The raw value to escape
 *
 * @return string The escaped value safe for iCalendar inclusion
 *
 * @see https://datatracker.ietf.org/doc/html/rfc5545#section-3.3.11
 */
function icalEscape(string $value): string
{
    // 📌 Order matters: escape backslash first
    // @see https://www.php.net/manual/en/function.str-replace.php
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace(';', '\\;', $value);
    $value = str_replace(',', '\\,', $value);
    $value = str_replace("\r\n", '\\n', $value);
    $value = str_replace("\n", '\\n', $value);
    $value = str_replace("\r", '\\n', $value);

    return $value;
}

// ==============================================================================
// 💰 buildPayload_paypal() - PayPal payment link payload
// ==============================================================================

/**
 * 💰 Build a PayPal payment link payload for QR code encoding
 *
 * Generates a PayPal.me or paypal.com/paypalme URL for receiving payments.
 * Optionally includes a pre-filled amount.
 *
 * Format: https://paypal.me/{username}/{amount}
 *
 * @param array $inputData Must contain 'username' or 'paypal_url'; optional 'amount'
 *
 * @return string The PayPal payment URL
 *
 * @see https://www.paypal.com/paypalme/ PayPal.me
 *
 * @example
 *   buildPayload_paypal(['username' => 'johndoe', 'amount' => '25.00']);
 *   // Returns: 'https://paypal.me/johndoe/25.00'
 */
function buildPayload_paypal(array $inputData): string
{
    // 📌 Check for a direct PayPal URL first
    if (isset($inputData['paypal_url'])) {
        $paypalUrlValue = $inputData['paypal_url'];
    } else {
        $paypalUrlValue = '';
    }
    $paypalUrl = trim($paypalUrlValue);

    if ($paypalUrl !== '') {
        // 🔍 Ensure the URL has a scheme
        $parsedScheme = parse_url($paypalUrl, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $paypalUrl = 'https://' . $paypalUrl;
        }
        return $paypalUrl;
    }

    // 📌 Build PayPal.me URL from username
    if (isset($inputData['username'])) {
        $paypalUsernameValue = $inputData['username'];
    } else {
        $paypalUsernameValue = '';
    }
    $username = trim($paypalUsernameValue);

    // ❌ Validate that a username or URL was provided
    if ($username === '') {
        throw new \InvalidArgumentException(
            'PayPal username or URL is required for PayPal-type QR codes.'
        );
    }

    // 📌 URL-encode the username for safe inclusion
    // @see https://www.php.net/manual/en/function.rawurlencode.php
    $payload = 'https://paypal.me/' . rawurlencode($username);

    // 📌 Append amount if provided
    if (isset($inputData['amount'])) {
        $paypalAmountValue = $inputData['amount'];
    } else {
        $paypalAmountValue = '';
    }
    $amount = trim($paypalAmountValue);
    if ($amount !== '' && is_numeric($amount)) {
        $payload .= '/' . $amount;
    }

    return $payload;
}

// ==============================================================================
// ₿ buildPayload_bitcoin() - Bitcoin payment URI payload
// ==============================================================================

/**
 * ₿ Build a Bitcoin payment URI payload for QR code encoding
 *
 * Generates a BIP-21 compliant bitcoin: URI with optional amount,
 * label, and message parameters.
 *
 * Format: bitcoin:{address}?amount={amount}&label={label}&message={message}
 *
 * @param array $inputData Must contain 'address'; optional 'amount', 'label', 'message'
 *
 * @return string The bitcoin: URI string
 *
 * @see https://github.com/bitcoin/bips/blob/master/bip-0021.mediawiki BIP-21 URI scheme
 *
 * @example
 *   buildPayload_bitcoin([
 *       'address' => '1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa',
 *       'amount'  => '0.005',
 *       'label'   => 'Donation',
 *   ]);
 *   // Returns: 'bitcoin:1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa?amount=0.005&label=Donation'
 */
function buildPayload_bitcoin(array $inputData): string
{
    // 📌 Extract the Bitcoin address (required)
    if (isset($inputData['address'])) {
        $addressValue = $inputData['address'];
    } else {
        $addressValue = '';
    }
    $address = trim($addressValue);

    // ❌ Validate that an address was provided
    if ($address === '') {
        throw new \InvalidArgumentException(
            'Bitcoin address is required for Bitcoin-type QR codes.'
        );
    }

    // 📌 Build the bitcoin: URI
    // @see https://github.com/bitcoin/bips/blob/master/bip-0021.mediawiki
    $payload = 'bitcoin:' . $address;

    // 📌 Build optional query parameters
    $queryParams = [];

    if (isset($inputData['amount'])) {
        $btcAmountValue = $inputData['amount'];
    } else {
        $btcAmountValue = '';
    }
    $amount = trim($btcAmountValue);
    if ($amount !== '' && is_numeric($amount)) {
        $queryParams[] = 'amount=' . $amount;
    }

    if (isset($inputData['label'])) {
        $btcLabelValue = $inputData['label'];
    } else {
        $btcLabelValue = '';
    }
    $label = trim($btcLabelValue);
    if ($label !== '') {
        $queryParams[] = 'label=' . rawurlencode($label);
    }

    if (isset($inputData['message'])) {
        $btcMessageValue = $inputData['message'];
    } else {
        $btcMessageValue = '';
    }
    $message = trim($btcMessageValue);
    if ($message !== '') {
        $queryParams[] = 'message=' . rawurlencode($message);
    }

    // 📌 Append query parameters if any
    if (!empty($queryParams)) {
        $payload .= '?' . implode('&', $queryParams);
    }

    return $payload;
}

// ==============================================================================
// 🎵 buildPayload_mp3() - MP3/Audio file URL payload
// ==============================================================================

/**
 * 🎵 Build an MP3/Audio URL payload for QR code encoding
 *
 * Generates a direct URL to an audio file. When scanned, the device
 * will open the URL in a browser or media player.
 *
 * @param array $inputData Must contain 'url' (the audio file URL)
 *
 * @return string The audio file URL
 *
 * @example
 *   buildPayload_mp3(['url' => 'https://example.com/audio/song.mp3']);
 *   // Returns: 'https://example.com/audio/song.mp3'
 */
function buildPayload_mp3(array $inputData): string
{
    // 📌 Extract the audio URL (required)
    if (isset($inputData['url'])) {
        $mp3UrlValue = $inputData['url'];
    } else {
        $mp3UrlValue = '';
    }
    $url = trim($mp3UrlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException('Audio file URL is required for MP3-type QR codes.');
    }

    // 🔍 Ensure the URL has a scheme
    // @see https://www.php.net/manual/en/function.parse-url.php
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
    }

    return $url;
}

// ==============================================================================
// 🎬 buildPayload_video() - Video URL payload
// ==============================================================================

/**
 * 🎬 Build a video URL payload for QR code encoding
 *
 * Generates a direct URL to a video file or streaming page. When scanned,
 * the device will open the URL in a browser or video player.
 *
 * @param array $inputData Must contain 'url' (the video URL)
 *
 * @return string The video URL
 *
 * @example
 *   buildPayload_video(['url' => 'https://example.com/video/demo.mp4']);
 *   // Returns: 'https://example.com/video/demo.mp4'
 */
function buildPayload_video(array $inputData): string
{
    // 📌 Extract the video URL (required)
    if (isset($inputData['url'])) {
        $videoUrlValue = $inputData['url'];
    } else {
        $videoUrlValue = '';
    }
    $url = trim($videoUrlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException('Video URL is required for video-type QR codes.');
    }

    // 🔍 Ensure the URL has a scheme
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
    }

    return $url;
}

// ==============================================================================
// 📄 buildPayload_pdf() - PDF document URL payload
// ==============================================================================

/**
 * 📄 Build a PDF document URL payload for QR code encoding
 *
 * Generates a direct URL to a PDF document. When scanned, the device
 * will open or download the PDF.
 *
 * @param array $inputData Must contain 'url' (the PDF file URL)
 *
 * @return string The PDF document URL
 *
 * @example
 *   buildPayload_pdf(['url' => 'https://example.com/docs/brochure.pdf']);
 *   // Returns: 'https://example.com/docs/brochure.pdf'
 */
function buildPayload_pdf(array $inputData): string
{
    // 📌 Extract the PDF URL (required)
    if (isset($inputData['url'])) {
        $pdfUrlValue = $inputData['url'];
    } else {
        $pdfUrlValue = '';
    }
    $url = trim($pdfUrlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException('PDF URL is required for PDF-type QR codes.');
    }

    // 🔍 Ensure the URL has a scheme
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
    }

    return $url;
}

// ==============================================================================
// 🖼️ buildPayload_image() - Image URL payload
// ==============================================================================

/**
 * 🖼️ Build an image URL payload for QR code encoding
 *
 * Generates a direct URL to an image file. When scanned, the device
 * will display the image in a browser.
 *
 * @param array $inputData Must contain 'url' (the image URL)
 *
 * @return string The image URL
 *
 * @example
 *   buildPayload_image(['url' => 'https://example.com/img/photo.jpg']);
 *   // Returns: 'https://example.com/img/photo.jpg'
 */
function buildPayload_image(array $inputData): string
{
    // 📌 Extract the image URL (required)
    if (isset($inputData['url'])) {
        $imageUrlValue = $inputData['url'];
    } else {
        $imageUrlValue = '';
    }
    $url = trim($imageUrlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException('Image URL is required for image-type QR codes.');
    }

    // 🔍 Ensure the URL has a scheme
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
    }

    return $url;
}

// ==============================================================================
// 📱 buildPayload_appstore() - App Store link payload
// ==============================================================================

/**
 * 📱 Build an App Store link payload for QR code encoding
 *
 * Generates a URL to an app on the Apple App Store or Google Play Store.
 * Accepts either a direct URL or builds one from the app_id.
 *
 * @param array $inputData Must contain 'url' or ('app_id' + 'platform')
 *
 * @return string The App Store/Google Play URL
 *
 * @see https://developer.apple.com/library/archive/qa/qa1633/_index.html Apple App Store links
 * @see https://developer.android.com/distribute/marketing-tools Google Play links
 *
 * @example
 *   buildPayload_appstore(['url' => 'https://apps.apple.com/app/id123456789']);
 *   // Returns: 'https://apps.apple.com/app/id123456789'
 *
 *   buildPayload_appstore(['app_id' => 'com.example.app', 'platform' => 'android']);
 *   // Returns: 'https://play.google.com/store/apps/details?id=com.example.app'
 */
function buildPayload_appstore(array $inputData): string
{
    // 📌 Check for a direct URL first
    if (isset($inputData['url'])) {
        $appUrlValue = $inputData['url'];
    } else {
        $appUrlValue = '';
    }
    $url = trim($appUrlValue);

    if ($url !== '') {
        // 🔍 Ensure the URL has a scheme
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from app_id and platform
    if (isset($inputData['app_id'])) {
        $appIdValue = $inputData['app_id'];
    } else {
        $appIdValue = '';
    }
    $appId = trim($appIdValue);

    if (isset($inputData['platform'])) {
        $platformValue = $inputData['platform'];
    } else {
        $platformValue = 'apple';
    }
    $platform = strtolower(trim($platformValue));

    // ❌ Validate that at least a URL or app_id was provided
    if ($appId === '') {
        throw new \InvalidArgumentException(
            'App Store URL or app ID is required for app store-type QR codes.'
        );
    }

    // 📌 Build platform-specific URL
    // A static QR code cannot auto-detect the device platform at scan time, so
    // when building from an app_id the platform MUST be explicitly chosen.
    // Validate it up front rather than silently emitting a malformed Apple URL.
    if ($platform === 'apple' || $platform === 'ios') {
        // ✅ Apple app IDs are numeric, optionally with a leading 'id' prefix
        //    (e.g. '123456789' or 'id123456789'). Normalise to the bare digits
        //    and reject anything non-numeric so we never emit a broken store URL
        //    like https://apps.apple.com/app/idcom.example.app.
        // @see https://www.php.net/manual/en/function.preg-match.php
        $appleId = $appId;
        if (preg_match('/^id(\d+)$/i', $appleId, $matches) === 1) {
            // 🧹 Strip the optional leading 'id' prefix to avoid 'idid...'.
            $appleId = $matches[1];
        }
        if (preg_match('/^\d+$/', $appleId) !== 1) {
            throw new \InvalidArgumentException(
                'Invalid Apple App Store app ID: "' . $appId . '". '
                . 'Apple app IDs must be numeric (optionally prefixed with "id"), e.g. "123456789".'
            );
        }
        // 📌 Apple App Store URL
        // @see https://developer.apple.com/library/archive/qa/qa1633/_index.html
        return 'https://apps.apple.com/app/id' . rawurlencode($appleId);
    } elseif ($platform === 'google' || $platform === 'android') {
        // ✅ Google Play app IDs are Android package names — reverse-DNS style:
        //    at least two dot-separated segments, each starting with a letter
        //    and containing only letters, digits and underscores
        //    (e.g. 'com.example.app'). Reject anything malformed.
        // @see https://developer.android.com/guide/topics/manifest/manifest-element#package
        // @see https://www.php.net/manual/en/function.preg-match.php
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $appId) !== 1) {
            throw new \InvalidArgumentException(
                'Invalid Google Play app ID: "' . $appId . '". '
                . 'Google Play app IDs must be a valid package name (reverse-DNS), e.g. "com.example.app".'
            );
        }
        // 📌 Google Play Store URL
        // @see https://developer.android.com/distribute/marketing-tools
        return 'https://play.google.com/store/apps/details?id=' . rawurlencode($appId);
    } else {
        // ❌ Anything else (e.g. the old 'auto' option) cannot be resolved to a
        //    concrete store URL — reject it instead of building a broken link.
        throw new \InvalidArgumentException(
            'Invalid app store platform: "' . $platform . '". '
            . 'Expected "apple" or "google" (a static QR code cannot auto-detect the platform).'
        );
    }
}

// ==============================================================================
// 👥 buildPayload_facebook() - Facebook profile/page URL payload
// ==============================================================================

/**
 * 👥 Build a Facebook profile or page URL payload for QR code encoding
 *
 * Generates a Facebook URL. Accepts either a direct URL or a username
 * to construct the profile/page URL.
 *
 * @param array $inputData Must contain 'url' or 'username'
 *
 * @return string The Facebook URL
 *
 * @example
 *   buildPayload_facebook(['username' => 'johndoe']);
 *   // Returns: 'https://facebook.com/johndoe'
 *
 *   buildPayload_facebook(['url' => 'https://facebook.com/pages/my-page']);
 *   // Returns: 'https://facebook.com/pages/my-page'
 */
function buildPayload_facebook(array $inputData): string
{
    // 📌 Check for a direct URL first
    if (isset($inputData['url'])) {
        $fbUrlValue = $inputData['url'];
    } else {
        $fbUrlValue = '';
    }
    $url = trim($fbUrlValue);

    if ($url !== '') {
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from username
    if (isset($inputData['username'])) {
        $fbUsernameValue = $inputData['username'];
    } else {
        $fbUsernameValue = '';
    }
    $username = trim($fbUsernameValue);

    // ❌ Validate that at least a URL or username was provided
    if ($username === '') {
        throw new \InvalidArgumentException(
            'Facebook URL or username is required for Facebook-type QR codes.'
        );
    }

    return 'https://facebook.com/' . rawurlencode($username);
}

// ==============================================================================
// 📺 buildPayload_youtube() - YouTube video/channel URL payload
// ==============================================================================

/**
 * 📺 Build a YouTube URL payload for QR code encoding
 *
 * Generates a YouTube URL. Accepts either a direct URL or a video_id
 * to construct the watch URL.
 *
 * @param array $inputData Must contain 'url' or 'video_id'
 *
 * @return string The YouTube URL
 *
 * @example
 *   buildPayload_youtube(['video_id' => 'dQw4w9WgXcQ']);
 *   // Returns: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
 *
 *   buildPayload_youtube(['url' => 'https://youtube.com/channel/UC12345']);
 *   // Returns: 'https://youtube.com/channel/UC12345'
 */
function buildPayload_youtube(array $inputData): string
{
    // 📌 Check for a direct URL first
    if (isset($inputData['url'])) {
        $ytUrlValue = $inputData['url'];
    } else {
        $ytUrlValue = '';
    }
    $url = trim($ytUrlValue);

    if ($url !== '') {
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from video_id
    if (isset($inputData['video_id'])) {
        $videoIdValue = $inputData['video_id'];
    } else {
        $videoIdValue = '';
    }
    $videoId = trim($videoIdValue);

    // ❌ Validate that at least a URL or video_id was provided
    if ($videoId === '') {
        throw new \InvalidArgumentException(
            'YouTube URL or video ID is required for YouTube-type QR codes.'
        );
    }

    return 'https://www.youtube.com/watch?v=' . rawurlencode($videoId);
}

// ==============================================================================
// 📶 buildPayload_wifi() - Wi-Fi network payload
// ==============================================================================

/**
 * 📶 Build a Wi-Fi network configuration payload for QR code encoding
 *
 * Generates a WIFI: string in the standard format used by QR code scanners
 * on Android and iOS. When scanned, the device will offer to connect to
 * the specified Wi-Fi network.
 *
 * Format: WIFI:T:{encryption};S:{ssid};P:{password};H:{hidden};;
 *
 * @param array $inputData Must contain 'ssid'; optional 'password', 'encryption', 'hidden'
 *
 * @return string The WIFI: configuration string
 *
 * @see https://github.com/zxing/zxing/wiki/Barcode-Contents#wi-fi-network-config Wi-Fi QR format
 *
 * @example
 *   buildPayload_wifi([
 *       'ssid'       => 'MyNetwork',
 *       'password'   => 'secretpass',
 *       'encryption' => 'WPA',
 *       'hidden'     => false,
 *   ]);
 *   // Returns: 'WIFI:T:WPA;S:MyNetwork;P:secretpass;H:false;;'
 */
function buildPayload_wifi(array $inputData): string
{
    // 📌 Extract the SSID (required)
    if (isset($inputData['ssid'])) {
        $ssid = $inputData['ssid'];
    } else {
        $ssid = '';
    }

    // ❌ Validate that an SSID was provided
    if (trim($ssid) === '') {
        throw new \InvalidArgumentException('Wi-Fi SSID (network name) is required for Wi-Fi-type QR codes.');
    }

    // 📌 Extract optional fields with defaults
    if (isset($inputData['password'])) {
        $password = $inputData['password'];
    } else {
        $password = '';
    }

    if (isset($inputData['encryption'])) {
        $encryptionValue = $inputData['encryption'];
    } else {
        $encryptionValue = 'WPA';
    }
    $encryption = strtoupper(trim($encryptionValue));

    if (isset($inputData['hidden'])) {
        $hidden = $inputData['hidden'];
    } else {
        $hidden = false;
    }

    // 📌 Validate encryption type
    // Supported types: WPA (includes WPA2/WPA3), WEP, nopass (open network)
    // @see https://github.com/zxing/zxing/wiki/Barcode-Contents#wi-fi-network-config
    $validEncryptions = ['WPA', 'WEP', 'nopass'];
    if (!in_array($encryption, $validEncryptions, true)) {
        // 📌 Default to WPA for any unrecognised encryption type
        $encryption = 'WPA';
    }

    // 📌 If no password is provided, set encryption to nopass (open network)
    if (trim($password) === '' && $encryption !== 'nopass') {
        $encryption = 'nopass';
    }

    // 📌 Convert hidden flag to string
    $hiddenStr = 'false';
    if ($hidden === true || $hidden === 'true' || $hidden === '1' || $hidden === 1) {
        $hiddenStr = 'true';
    }

    // 📌 Escape special characters in SSID and password for WIFI: format
    // The WIFI: format requires escaping: \, ;, ,, "
    // @see https://github.com/zxing/zxing/wiki/Barcode-Contents#wi-fi-network-config
    $escapedSsid     = wifiEscape($ssid);
    $escapedPassword = wifiEscape($password);

    // 📌 Build the WIFI: configuration string
    $payload = 'WIFI:'
        . 'T:' . $encryption . ';'
        . 'S:' . $escapedSsid . ';'
        . 'P:' . $escapedPassword . ';'
        . 'H:' . $hiddenStr . ';'
        . ';';

    return $payload;
}

// ==============================================================================
// 🔧 wifiEscape() - Escape special characters in Wi-Fi values
// ==============================================================================

/**
 * 🔧 Escape special characters in Wi-Fi SSID and password values
 *
 * The WIFI: QR format requires escaping backslash, semicolon, colon,
 * comma, and double-quote characters.
 *
 * @param string $value The raw value to escape
 *
 * @return string The escaped value safe for WIFI: string inclusion
 *
 * @see https://github.com/zxing/zxing/wiki/Barcode-Contents#wi-fi-network-config
 * @see https://www.php.net/manual/en/function.str-replace.php
 */
function wifiEscape(string $value): string
{
    // 📌 Escape special characters used by the WIFI: format parser
    // Order matters: escape backslash first to prevent double-escaping
    // @see https://www.php.net/manual/en/function.str-replace.php
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace(';', '\\;', $value);
    $value = str_replace(',', '\\,', $value);
    $value = str_replace('"', '\\"', $value);
    $value = str_replace(':', '\\:', $value);

    return $value;
}

// ==============================================================================
// 💼 buildPayload_linkedin() - LinkedIn profile URL payload
// ==============================================================================

/**
 * 💼 Build a LinkedIn profile URL payload for QR code encoding
 *
 * Generates a LinkedIn profile URL. Accepts either a direct URL or a
 * username/profile ID to construct the profile URL.
 *
 * @param array $inputData Must contain 'url' or 'username'
 *
 * @return string The LinkedIn profile URL
 *
 * @example
 *   buildPayload_linkedin(['username' => 'johndoe']);
 *   // Returns: 'https://www.linkedin.com/in/johndoe'
 *
 *   buildPayload_linkedin(['url' => 'https://linkedin.com/company/acme']);
 *   // Returns: 'https://linkedin.com/company/acme'
 */
function buildPayload_linkedin(array $inputData): string
{
    // 📌 Check for a direct URL first
    if (isset($inputData['url'])) {
        $liUrlValue = $inputData['url'];
    } else {
        $liUrlValue = '';
    }
    $url = trim($liUrlValue);

    if ($url !== '') {
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from username/profile ID
    if (isset($inputData['username'])) {
        $liUsernameValue = $inputData['username'];
    } else {
        $liUsernameValue = '';
    }
    $username = trim($liUsernameValue);

    // ❌ Validate that at least a URL or username was provided
    if ($username === '') {
        throw new \InvalidArgumentException(
            'LinkedIn URL or username is required for LinkedIn-type QR codes.'
        );
    }

    return 'https://www.linkedin.com/in/' . rawurlencode($username);
}

// ==============================================================================
// 💬 buildPayload_facebook_messenger() - Facebook Messenger (m.me) payload
// ==============================================================================

/**
 * 💬 Build a Facebook Messenger deep-link payload for QR code encoding
 *
 * Generates an m.me short link that opens a Messenger conversation with the
 * given page/profile username. Accepts either a direct m.me/facebook.com URL
 * or a bare username (a leading '@' is stripped). The username is validated
 * against Facebook's permitted character set before the link is built.
 *
 * Format: https://m.me/{username}
 *
 * @param array $inputData Must contain 'username' or 'url'
 *
 * @return string The Messenger m.me URL
 *
 * @throws \InvalidArgumentException If no username/URL is given, or the
 *         username contains characters Facebook does not permit.
 *
 * @see https://developers.facebook.com/docs/messenger-platform/discovery/m-me-links/
 *
 * @example
 *   buildPayload_facebook_messenger(['username' => '@acme.support']);
 *   // Returns: 'https://m.me/acme.support'
 *
 *   buildPayload_facebook_messenger(['url' => 'm.me/acme']);
 *   // Returns: 'https://m.me/acme'
 */
function buildPayload_facebook_messenger(array $inputData): string
{
    // 📌 Check for a direct URL first (m.me/... or facebook.com/messages/...)
    if (isset($inputData['url'])) {
        $msgrUrlValue = $inputData['url'];
    } else {
        $msgrUrlValue = '';
    }
    $url = trim($msgrUrlValue);

    if ($url !== '') {
        // 🔍 Ensure the URL has a scheme
        // @see https://www.php.net/manual/en/function.parse-url.php
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from a bare username
    if (isset($inputData['username'])) {
        $msgrUsernameValue = $inputData['username'];
    } else {
        $msgrUsernameValue = '';
    }
    $username = trim($msgrUsernameValue);

    // 🧹 Strip a single leading '@' that users often include (e.g. "@acme")
    // @see https://www.php.net/manual/en/function.ltrim.php
    if ($username !== '' && $username[0] === '@') {
        $username = ltrim($username, '@');
    }

    // ❌ Validate that at least a URL or username was provided
    if ($username === '') {
        throw new \InvalidArgumentException(
            'A Messenger username or URL is required for Facebook Messenger-type QR codes.'
        );
    }

    // ✅ Validate the username against Facebook's permitted characters.
    // Facebook usernames allow letters, digits and full stops (5–50 chars),
    // but we accept hyphens/underscores too for forward-compatibility while
    // still rejecting anything that would corrupt the m.me path (slashes,
    // spaces, query chars, etc.).
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/^[A-Za-z0-9._-]+$/', $username) !== 1) {
        throw new \InvalidArgumentException(
            'Invalid Messenger username: "' . $username . '". '
            . 'Only letters, digits, dots, hyphens and underscores are allowed.'
        );
    }

    // 📌 Build the m.me deep link (username already known-safe, but encode for
    //    defence in depth so any future relaxation cannot inject path chars).
    // @see https://www.php.net/manual/en/function.rawurlencode.php
    return 'https://m.me/' . rawurlencode($username);
}

// ==============================================================================
// 📸 buildPayload_instagram() - Instagram profile URL payload
// ==============================================================================

/**
 * 📸 Build an Instagram profile URL payload for QR code encoding
 *
 * Generates an instagram.com profile link from a username (a leading '@' is
 * stripped) or passes through a direct Instagram URL. The username is
 * validated against Instagram's permitted character set (letters, digits,
 * dots and underscores) before the link is built.
 *
 * Format: https://instagram.com/{username}
 *
 * @param array $inputData Must contain 'username' or 'url'
 *
 * @return string The Instagram profile URL
 *
 * @throws \InvalidArgumentException If no username/URL is given, or the
 *         username contains characters Instagram does not permit.
 *
 * @see https://help.instagram.com/ Instagram username rules
 *
 * @example
 *   buildPayload_instagram(['username' => '@natgeo']);
 *   // Returns: 'https://instagram.com/natgeo'
 *
 *   buildPayload_instagram(['url' => 'instagram.com/natgeo']);
 *   // Returns: 'https://instagram.com/natgeo'
 */
function buildPayload_instagram(array $inputData): string
{
    // 📌 Check for a direct URL first
    if (isset($inputData['url'])) {
        $igUrlValue = $inputData['url'];
    } else {
        $igUrlValue = '';
    }
    $url = trim($igUrlValue);

    if ($url !== '') {
        // 🔍 Ensure the URL has a scheme
        // @see https://www.php.net/manual/en/function.parse-url.php
        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        if ($parsedScheme === null || $parsedScheme === false) {
            $url = 'https://' . $url;
        }
        return $url;
    }

    // 📌 Build from a bare username
    if (isset($inputData['username'])) {
        $igUsernameValue = $inputData['username'];
    } else {
        $igUsernameValue = '';
    }
    $username = trim($igUsernameValue);

    // 🧹 Strip a single leading '@' that users often include (e.g. "@natgeo")
    // @see https://www.php.net/manual/en/function.ltrim.php
    if ($username !== '' && $username[0] === '@') {
        $username = ltrim($username, '@');
    }

    // ❌ Validate that at least a URL or username was provided
    if ($username === '') {
        throw new \InvalidArgumentException(
            'An Instagram username or URL is required for Instagram-type QR codes.'
        );
    }

    // ✅ Validate the username against Instagram's permitted characters.
    // Instagram handles allow letters, digits, dots and underscores only.
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/^[A-Za-z0-9._]+$/', $username) !== 1) {
        throw new \InvalidArgumentException(
            'Invalid Instagram username: "' . $username . '". '
            . 'Only letters, digits, dots and underscores are allowed.'
        );
    }

    // 📌 Build the profile URL (username already known-safe; encode defensively).
    // @see https://www.php.net/manual/en/function.rawurlencode.php
    return 'https://instagram.com/' . rawurlencode($username);
}

// ==============================================================================
// ⭐ buildPayload_rating() - Review / rating URL payload
// ==============================================================================

/**
 * ⭐ Build a review/rating URL payload for QR code encoding
 *
 * Directs a scanner to a place where they can leave a review or rating
 * (e.g. a Google review link, a Trustpilot page, an App Store review URL).
 * The supplied URL is validated as a real http(s) URL; a scheme is prepended
 * when missing. Designed to be extensible — additional shorthand sources can
 * be mapped to full review URLs here in future without changing the seed.
 *
 * Format: {validated review URL}
 *
 * @param array $inputData Must contain 'url' (the review/rating URL)
 *
 * @return string The validated review URL
 *
 * @throws \InvalidArgumentException If no URL is given or it is not a valid
 *         http(s) URL.
 *
 * @see https://www.php.net/manual/en/filter.filters.validate.php
 *
 * @example
 *   buildPayload_rating(['url' => 'https://g.page/r/CcExampleReview/review']);
 *   // Returns: 'https://g.page/r/CcExampleReview/review'
 *
 *   buildPayload_rating(['url' => 'trustpilot.com/review/example.com']);
 *   // Returns: 'https://trustpilot.com/review/example.com'
 */
function buildPayload_rating(array $inputData): string
{
    // 📌 Extract the review/rating URL (required)
    if (isset($inputData['url'])) {
        $ratingUrlValue = $inputData['url'];
    } else {
        $ratingUrlValue = '';
    }
    $url = trim($ratingUrlValue);

    // ❌ Validate that a URL was provided
    if ($url === '') {
        throw new \InvalidArgumentException(
            'A review/rating URL is required for rating-type QR codes.'
        );
    }

    // 🔍 Ensure the URL has a scheme; default to https:// when bare.
    // @see https://www.php.net/manual/en/function.parse-url.php
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
        $parsedScheme = 'https';
    }

    // ✅ Only http(s) review links make sense for a rating QR code.
    $scheme = strtolower((string) $parsedScheme);
    if ($scheme !== 'http' && $scheme !== 'https') {
        throw new \InvalidArgumentException(
            'Invalid review/rating URL scheme: "' . $scheme . '". '
            . 'Only http and https review links are supported.'
        );
    }

    // ✅ Validate the overall URL shape with the filter extension.
    // @see https://www.php.net/manual/en/filter.filters.validate.php
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        throw new \InvalidArgumentException(
            'Invalid review/rating URL: "' . $url . '".'
        );
    }

    return $url;
}

// ==============================================================================
// 🔗 buildPayload_deeplink() - App deep-linking payload (FG-007)
// ==============================================================================

/**
 * 🔗 Build an app deep-linking payload for QR code encoding
 *
 * 🧭 Design choice — why a static QR can only encode a single https link:
 *   A printed (static) QR code is just a fixed string; it has NO ability to
 *   branch on the scanning device's OS or on whether an app is installed.
 *   Encoding a raw custom scheme (e.g. myapp://path) only works for users who
 *   already have the app, and fails to a "cannot open" error for everyone else.
 *
 *   The robust, future-proof approach is therefore to encode an https
 *   Universal Link (iOS) / App Link (Android). The operating system itself
 *   performs the routing: if the app that claims that domain is installed it
 *   opens directly in-app; otherwise the SAME url opens in the browser (the
 *   web fallback). The QR encodes only that one https link — the OS does the
 *   "app if installed, else web" decision at scan time.
 *
 * The optional app_scheme and fallback_url fields are accepted for
 * DOCUMENTATION / record-keeping only (so the QR's owner can note the custom
 * scheme and an explicit web fallback). They are validated when present but
 * are NOT part of the encoded payload — the encoded payload is always the
 * single https Universal/App Link.
 *
 * @param array $inputData Required: 'url' (the https Universal/App Link).
 *                         Optional: 'app_scheme' (e.g. 'myapp'), 'fallback_url'
 *                         (an http(s) web fallback) — both documentation-only.
 *
 * @return string The https Universal/App Link to encode
 *
 * @throws \InvalidArgumentException If the link is missing, not http(s), or not
 *         a valid URL; or if a supplied fallback_url is not a valid http(s) URL.
 *
 * @see https://developer.apple.com/ios/universal-links/ iOS Universal Links
 * @see https://developer.android.com/training/app-links Android App Links
 * @see https://www.php.net/manual/en/filter.filters.validate.php
 *
 * @example
 *   buildPayload_deeplink(['url' => 'https://example.com/app/item/42']);
 *   // Returns: 'https://example.com/app/item/42'
 *
 *   buildPayload_deeplink([
 *       'url'          => 'example.com/open/thing',
 *       'app_scheme'   => 'myapp',
 *       'fallback_url' => 'https://example.com/get-the-app',
 *   ]);
 *   // Returns: 'https://example.com/open/thing'  (scheme prepended; app_scheme
 *   //          and fallback_url documented but not encoded)
 */
function buildPayload_deeplink(array $inputData): string
{
    // 📌 Extract the primary Universal/App Link (required)
    if (isset($inputData['url'])) {
        $deeplinkUrlValue = $inputData['url'];
    } else {
        $deeplinkUrlValue = '';
    }
    $url = trim($deeplinkUrlValue);

    // ❌ Validate that a link was provided
    if ($url === '') {
        throw new \InvalidArgumentException(
            'A Universal/App Link (https URL) is required for deep link-type QR codes.'
        );
    }

    // 🔍 Ensure the link has a scheme; default to https:// when bare so a user
    //    can type 'example.com/path' and get a proper Universal Link.
    // @see https://www.php.net/manual/en/function.parse-url.php
    $parsedScheme = parse_url($url, PHP_URL_SCHEME);
    if ($parsedScheme === null || $parsedScheme === false) {
        $url = 'https://' . $url;
        $parsedScheme = 'https';
    }

    // ✅ Universal/App Links MUST be http(s) — the whole point is that the OS
    //    routes an https link to the app (if installed) or the browser (if not).
    //    A custom-scheme link here would defeat the static-QR fallback design.
    $scheme = strtolower((string) $parsedScheme);
    if ($scheme !== 'http' && $scheme !== 'https') {
        throw new \InvalidArgumentException(
            'Invalid deep link scheme: "' . $scheme . '". '
            . 'A Universal/App Link must be an http or https URL so the OS can '
            . 'route it to the app if installed, else the web.'
        );
    }

    // ✅ Validate the overall URL shape with the filter extension.
    // @see https://www.php.net/manual/en/filter.filters.validate.php
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        throw new \InvalidArgumentException(
            'Invalid deep link URL: "' . $url . '".'
        );
    }

    // 📝 Optional fallback_url is documentation-only, but if the owner supplies
    //    one we still validate it as a real http(s) URL so a typo is caught at
    //    build time. It is intentionally NOT encoded into the payload.
    if (isset($inputData['fallback_url'])) {
        $fallbackValue = $inputData['fallback_url'];
    } else {
        $fallbackValue = '';
    }
    $fallbackUrl = trim($fallbackValue);
    if ($fallbackUrl !== '') {
        $fallbackScheme = parse_url($fallbackUrl, PHP_URL_SCHEME);
        if ($fallbackScheme === null || $fallbackScheme === false) {
            $fallbackUrl = 'https://' . $fallbackUrl;
            $fallbackScheme = 'https';
        }
        $fallbackScheme = strtolower((string) $fallbackScheme);
        if ($fallbackScheme !== 'http' && $fallbackScheme !== 'https') {
            throw new \InvalidArgumentException(
                'Invalid fallback URL scheme: "' . $fallbackScheme . '". '
                . 'The web fallback must be an http or https URL.'
            );
        }
        if (filter_var($fallbackUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException(
                'Invalid fallback URL: "' . $fallbackUrl . '".'
            );
        }
    }

    // 📌 The encoded payload is ALWAYS the single https Universal/App Link.
    //    app_scheme / fallback_url are documentation-only and never encoded —
    //    the OS, not the QR string, performs the app-vs-web routing.
    return $url;
}

// ==============================================================================
// 🏷️ buildPayload_gs1_product() - GS1 Digital Link payload (FG-009)
// ==============================================================================

/**
 * 🏷️ Build a GS1 Digital Link URI payload for QR code encoding
 *
 * Encodes product identity as a GS1 Digital Link — a web URI whose path carries
 * GS1 Application Identifiers (AIs). A single QR can then resolve to product
 * info, while remaining a scannable structured product code.
 *
 * URI shape (canonical AI order):
 *   https://<resolver>/01/{GTIN}[/10/{batch}][/21/{serial}][?17={expiry}]
 *     - AI 01 = GTIN          (Global Trade Item Number, required)
 *     - AI 10 = batch / lot   (optional, key-qualifier path segment)
 *     - AI 21 = serial number (optional, key-qualifier path segment)
 *     - AI 17 = expiry        (optional, YYMMDD, carried as a query parameter)
 *
 * The resolver host is configurable (defaults to id.gs1.org, GS1's canonical
 * resolver). Provide 'resolver' to point at your own GS1-conformant resolver.
 *
 * @param array $inputData Required: 'gtin' (8/12/13/14 digits).
 *                         Optional: 'batch' (AI 10), 'serial' (AI 21),
 *                         'expiry' (AI 17, YYMMDD), 'resolver' (host).
 *
 * @return string The GS1 Digital Link URI
 *
 * @throws \InvalidArgumentException If the GTIN is missing/invalid, or expiry
 *         is not a valid YYMMDD date.
 *
 * @see https://www.gs1.org/standards/gs1-digital-link GS1 Digital Link standard
 * @see https://ref.gs1.org/standards/digital-link/ GS1 Digital Link URI syntax
 * @see https://www.gs1.org/standards/barcodes/application-identifiers GS1 AIs
 * @see https://www.php.net/manual/en/function.preg-match.php
 *
 * @example
 *   buildPayload_gs1_product(['gtin' => '09521234543213']);
 *   // Returns: 'https://id.gs1.org/01/09521234543213'
 *
 *   buildPayload_gs1_product([
 *       'gtin'   => '09521234543213',
 *       'batch'  => 'LOT42',
 *       'serial' => 'SN0001',
 *       'expiry' => '261231',
 *   ]);
 *   // Returns: 'https://id.gs1.org/01/09521234543213/10/LOT42/21/SN0001?17=261231'
 */
function buildPayload_gs1_product(array $inputData): string
{
    // 📌 Extract the GTIN (AI 01, required)
    if (isset($inputData['gtin'])) {
        $gtinValue = $inputData['gtin'];
    } else {
        $gtinValue = '';
    }
    $gtin = trim((string) $gtinValue);

    // ❌ Validate that a GTIN was provided
    if ($gtin === '') {
        throw new \InvalidArgumentException(
            'A GTIN is required for GS1 product-type QR codes.'
        );
    }

    // ✅ A GTIN is 8, 12, 13 or 14 numeric digits (GTIN-8/12/13/14).
    //    Reject anything with non-digits or an unsupported length so we never
    //    emit a malformed GS1 Digital Link.
    // @see https://www.gs1.org/standards/id-keys/gtin
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/^\d{8}$|^\d{12}$|^\d{13}$|^\d{14}$/', $gtin) !== 1) {
        throw new \InvalidArgumentException(
            'Invalid GTIN: "' . $gtin . '". '
            . 'A GTIN must be 8, 12, 13 or 14 digits.'
        );
    }

    // 📌 Resolve the resolver host (configurable; default id.gs1.org).
    //    Strip any scheme/path the user pasted so we only keep the host[:port].
    // @see https://ref.gs1.org/standards/digital-link/
    if (isset($inputData['resolver'])) {
        $resolverValue = $inputData['resolver'];
    } else {
        $resolverValue = '';
    }
    $resolver = trim((string) $resolverValue);
    if ($resolver === '') {
        $resolver = 'id.gs1.org';
    }
    // 🧹 Drop any leading scheme (https://) and any trailing slash/path.
    // @see https://www.php.net/manual/en/function.preg-replace.php
    $resolver = preg_replace('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', '', $resolver);
    $resolver = rtrim($resolver, '/');
    // ✂️ Keep only the authority (host[:port]); discard any path the user added.
    $slashPos = strpos($resolver, '/');
    if ($slashPos !== false) {
        $resolver = substr($resolver, 0, $slashPos);
    }
    if ($resolver === '') {
        $resolver = 'id.gs1.org';
    }

    // 📌 Begin the GS1 Digital Link URI with the primary key (AI 01 / GTIN).
    $payload = 'https://' . $resolver . '/01/' . rawurlencode($gtin);

    // 📌 AI 10 — batch/lot (optional key qualifier, path segment).
    if (isset($inputData['batch'])) {
        $batchValue = $inputData['batch'];
    } else {
        $batchValue = '';
    }
    $batch = trim((string) $batchValue);
    if ($batch !== '') {
        // 🔒 Encode so any AI-significant characters ('/', '?', etc.) cannot
        //    corrupt the Digital Link path structure.
        // @see https://www.php.net/manual/en/function.rawurlencode.php
        $payload .= '/10/' . rawurlencode($batch);
    }

    // 📌 AI 21 — serial number (optional key qualifier, path segment).
    if (isset($inputData['serial'])) {
        $serialValue = $inputData['serial'];
    } else {
        $serialValue = '';
    }
    $serial = trim((string) $serialValue);
    if ($serial !== '') {
        $payload .= '/21/' . rawurlencode($serial);
    }

    // 📌 AI 17 — expiry date (optional), carried as a query parameter.
    //    GS1 AI 17 is a 6-digit YYMMDD date.
    // @see https://www.gs1.org/standards/barcodes/application-identifiers
    if (isset($inputData['expiry'])) {
        $expiryValue = $inputData['expiry'];
    } else {
        $expiryValue = '';
    }
    $expiry = trim((string) $expiryValue);
    if ($expiry !== '') {
        // ✅ Validate the YYMMDD shape: 6 digits, MM 01-12, DD 00-31.
        //    (GS1 permits DD = 00 to mean "end of month", so 00 is allowed.)
        // @see https://www.php.net/manual/en/function.preg-match.php
        if (preg_match('/^\d{2}(0[1-9]|1[0-2])(0[0-9]|[12]\d|3[01])$/', $expiry) !== 1) {
            throw new \InvalidArgumentException(
                'Invalid expiry date: "' . $expiry . '". '
                . 'GS1 AI 17 expiry must be in YYMMDD format (e.g. 261231).'
            );
        }
        $payload .= '?17=' . rawurlencode($expiry);
    }

    return $payload;
}

// ==============================================================================
// 🔗 buildPayload_dynamic_url() - Dynamic (editable) code payload (WP4c, #166)
// ==============================================================================

/**
 * 🔗 Build the text printed in a dynamic QR code: the short-link address plus
 *    the code's short code, for example "https://QRmy.Link/Ab3dE9x" (plan
 *    section 0.7; Go2My.Link answers that address, decision 0027).
 *
 * Unlike every OTHER builder in this file, nothing here comes from what the
 * visitor typed. It is drawn ONLY when ALL of these hold, and refused
 * (InvalidArgumentException) otherwise:
 *   1. the create flow has granted permission for this very code in this
 *      request (dynamicQrPayloadPermit(), fn_redirects.php) - so generate,
 *      preview, bulk, the no-JavaScript form, or any route added later, can
 *      never draw a dynamic code from typed-in details;
 *   2. the code's row is read fresh from the database and is printable
 *      (dynamicQrRowIsPrintable(): syncState "active", switched on, not
 *      suspended - "active" is the only state ever drawn);
 *   3. the code was made by this copy of the site (#210 P4,
 *      siteCopyRowForeignRefusal());
 *   4. the short-link address - the one stored with the code when it was
 *      made (#210 P4, upgrade 0042), else dynamic_redirect_base_url,
 *      https://QRmy.Link by default; alpha uses https://alpha.QRmy.Link,
 *      decision 0030 - is an https address.
 *
 * @param array $inputData Must contain 'redirect_uuid' (set by the create flow, never typed).
 *
 * @return string The payload: "{short-link address}/{short code}".
 *
 * @throws \InvalidArgumentException When any of the above does not hold.
 *
 * @see _functions/fn_redirects.php     - dynamicQrPayloadPermit(), dynamicQrRowIsPrintable()
 * @see _functions/fn_api_redirects.php - fetchRedirectRowByUuid(), createDynamicRedirectForOwner()
 * @see _functions/fn_api_generate.php  - handleGenerateDynamic(), the only caller that grants permission
 *
 * @example
 *   dynamicQrPayloadPermit('grant', $uuid);
 *   buildPayload_dynamic_url(['redirect_uuid' => $uuid]);
 *   // Returns: 'https://QRmy.Link/Ab3dE9x'
 */
function buildPayload_dynamic_url(array $inputData): string
{
    // 📌 Extract the code's id from input data.
    if (isset($inputData['redirect_uuid'])) {
        $redirectUuidValue = $inputData['redirect_uuid'];
    } else {
        $redirectUuidValue = '';
    }
    $redirectUuid = strtolower(trim((string) $redirectUuidValue));

    // ❌ The id must be present and a well-formed UUID v4.
    if ($redirectUuid === '' || !function_exists('isValidRedirectUuid') || !isValidRedirectUuid($redirectUuid)) {
        throw new \InvalidArgumentException('A dynamic code is needed for this type of QR code.');
    }

    // 🎫 1. Only the create flow may draw a dynamic code.
    if (!function_exists('dynamicQrPayloadPermit') || !dynamicQrPayloadPermit('check', $redirectUuid)) {
        throw new \InvalidArgumentException(
            'Dynamic codes cannot be drawn from typed-in details. Make one with type "dynamic_url" and a "destination_url" on /api/v1/generate.'
        );
    }

    // 🖨️ 2. Read fresh, and only "active" is ever drawn.
    $row = null;
    if (function_exists('fetchRedirectRowByUuid')) {
        $row = fetchRedirectRowByUuid($redirectUuid);
    }
    if ($row === null || !function_exists('dynamicQrRowIsPrintable') || !dynamicQrRowIsPrintable($row)) {
        throw new \InvalidArgumentException('This dynamic code is not active, so it cannot be drawn.');
    }

    // 🏷️ #210 P4: only the copy of the site that made the code draws it
    //    (the second lock; the member's picture route refuses first).
    if (!function_exists('siteCopyRowForeignRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
    }
    $foreign = siteCopyRowForeignRefusal($row);
    if ($foreign !== '') {
        throw new \InvalidArgumentException($foreign);
    }

    // 🌐 3. The short-link address (owner-editable, decision 0030).
    // 🔌 #210 part 2: a test copy never falls back to live's short-link
    //    address; without its own the picture is refused below ("not set up").
    // 🔗 #210 P4: the address stored with the code when it was made
    //    (upgrade 0042), else the setting (dynamicQrShortLinkBaseOf(),
    //    fn_api_redirects.php, which fetchRedirectRowByUuid() above comes from).
    $baseUrl = dynamicQrShortLinkBaseOf($row);

    $baseHost = parse_url($baseUrl, PHP_URL_HOST);
    if (stripos($baseUrl, 'https://') !== 0 || !is_string($baseHost) || $baseHost === '') {
        throw new \InvalidArgumentException('The short-link address for dynamic codes is not set up.');
    }

    return $baseUrl . '/' . (string) $row['shortCode'];
}
