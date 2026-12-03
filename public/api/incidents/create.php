<?php
declare(strict_types=1);

// Never print PHP warnings into the response (they would break the JSON).
// Errors still go to the Render logs.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 *
 * Saves emergency reports into public.emergency_incidents.
 *
 * Accepts EITHER:
 *   - multipart/form-data (photo as file field "photo"), or
 *   - application/json   (photo as base64 string, optionally a data URL,
 *                         in "photo", "photo_base64", "photo_data" or "image")
 *
 * Creates PostGIS geometry from longitude/latitude.
 * Saves the optional photo to disk and stores its relative path in photo_path.
 */

// --------------------------------------------------
// 1. CORS CONFIGURATION
// --------------------------------------------------

$allowedOrigin = 'https://mdrrmo-constituents-92b5.hatchable.site/';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// 2. HELPERS
// --------------------------------------------------

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

const MAX_PHOTO_BYTES = 5 * 1024 * 1024; // 5 MB

const ALLOWED_PHOTO_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];

/**
 * Validate raw image bytes and return [mime, extension].
 * Responds with 422 on failure.
 */
function validatePhotoBytes(string $bytes): array
{
    if ($bytes === '') {
        respond(422, ['success' => false, 'message' => 'The photo is empty.']);
    }

    if (strlen($bytes) > MAX_PHOTO_BYTES) {
        respond(422, ['success' => false, 'message' => 'The photo must not exceed 5 MB.']);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->buffer($bytes);

    if (!isset(ALLOWED_PHOTO_MIMES[$mime])) {
        respond(422, ['success' => false, 'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.']);
    }

    return [$mime, ALLOWED_PHOTO_MIMES[$mime]];
}

// --------------------------------------------------
// 3. CHECK REQUEST METHOD
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, ['success' => false, 'message' => 'Use POST to submit an emergency report.']);
}

// --------------------------------------------------
// 4. DATABASE CONNECTION, INPUT, VALIDATION
// --------------------------------------------------

$savedPhotoAbsolute = null; // so we can clean up if the insert fails

try {

    require_once _DIR_ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
    }

    // ---- Read input: JSON body or multipart/form-data ----
    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $input = [];

    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);

        if (!is_array($decoded)) {
            respond(400, ['success' => false, 'message' => 'Invalid JSON request body.']);
        }

        $input = $decoded;
    } else {
        $input = $_POST;
    }

    $emergencyType = trim((string)($input['emergency_type'] ?? ''));
    $description   = trim((string)($input['description'] ?? ''));
    $personsRaw    = $input['persons_affected'] ?? null;
    $latitudeRaw   = $input['latitude'] ?? null;
    $longitudeRaw  = $input['longitude'] ?? null;
    $accuracyRaw   = $input['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other',
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, ['success' => false, 'message' => 'Please select a valid emergency type.']);
    }

    if ($description === '') {
        respond(422, ['success' => false, 'message' => 'Please describe the emergency.']);
    }

    if (mb_strlen($description) > 5000) {
        respond(422, ['success' => false, 'message' => 'The description must not exceed 5000 characters.']);
    }

    // persons_affected may arrive as int (JSON) or string (form data)
    if (
        $personsRaw === null ||
        $personsRaw === '' ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, ['success' => false, 'message' => 'Enter a valid number of persons affected.']);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, ['success' => false, 'message' => 'Valid GPS latitude and longitude are required.']);
    }

    $latitude        = (float)$latitudeRaw;
    $longitude       = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        !is_finite($latitude) || !is_finite($longitude) ||
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, ['success' => false, 'message' => 'GPS coordinates are outside the valid range.']);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {
            respond(422, ['success' => false, 'message' => 'GPS accuracy must be a non-negative number.']);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // --------------------------------------------------
    // 5. OPTIONAL PHOTO (validate first, save after DB connects)
    // --------------------------------------------------

    $photoBytes = null;
    $photoExt   = null;

    // (a) multipart upload
    if (
        isset($_FILES['photo']) &&
        is_array($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {
            respond(422, ['success' => false, 'message' => 'The photo upload failed. Please try again.']);
        }

        if (!is_uploaded_file($photo['tmp_name'])) {
            respond(422, ['success' => false, 'message' => 'Invalid photo upload.']);
        }

        $photoBytes = (string)file_get_contents($photo['tmp_name']);
        [, $photoExt] = validatePhotoBytes($photoBytes);
    }

    // (b) base64 string inside JSON
    if ($photoBytes === null) {
        $b64 = null;

        foreach (['photo', 'photo_base64', 'photo_data', 'image'] as $key) {
            if (isset($input[$key]) && is_string($input[$key]) && $input[$key] !== '') {
                $b64 = $input[$key];
                break;
            }
        }

        if ($b64 !== null) {
            // Strip "data:image/png;base64," prefix if present.
            if (preg_match('/^data:[^;]+;base64,/i', $b64) === 1) {
                $b64 = (string)preg_replace('/^data:[^;]+;base64,/i', '', $b64);
            }

            $decodedPhoto = base64_decode($b64, true);

            if ($decodedPhoto === false) {
                respond(422, ['success' => false, 'message' => 'The photo data is not valid.']);
            }

            $photoBytes = $decodedPhoto;
            [, $photoExt] = validatePhotoBytes($photoBytes);
        }
    }

    // --------------------------------------------------
    // 6. CONNECT TO POSTGRESQL
    // --------------------------------------------------

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Database connection did not return a PDO instance.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // --------------------------------------------------
    // 7. SAVE PHOTO TO DISK (if provided)
    // --------------------------------------------------

    /*
     * Photos are saved to <public>/uploads/incidents/ and the relative path
     * (e.g. "uploads/incidents/inc_20261203_ab12cd34.jpg") goes in photo_path.
     *
     * NOTE: On Render, the container disk is EPHEMERAL. Files are lost on
     * every redeploy/restart unless you attach a Render Disk (paid) or use
     * external storage (S3, Cloudinary, Supabase Storage...).
     * Set UPLOAD_DIR in Render's Environment to a mounted disk path if you
     * add one, e.g. /var/data/incidents
     */

    $photoPathForDb = null;
    $photoSaved = false;

    if ($photoBytes !== null && $photoExt !== null) {
        $baseDir = getenv('UPLOAD_DIR') ?: (_DIR_ . '/../../uploads/incidents');

        try {
            if (!is_dir($baseDir) && !@mkdir($baseDir, 0755, true) && !is_dir($baseDir)) {
                throw new RuntimeException('Could not create upload directory.');
            }

            $filename = sprintf(
                'inc_%s_%s.%s',
                gmdate('Ymd_His'),
                bin2hex(random_bytes(4)),
                $photoExt
            );

            $target = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

            if (@file_put_contents($target, $photoBytes) === false) {
                throw new RuntimeException('Could not write photo file.');
            }

            $savedPhotoAbsolute = $target;
            $photoPathForDb = 'uploads/incidents/' . $filename;
            $photoSaved = true;
        } catch (Throwable $photoError) {
            // Do not lose the emergency report because of a photo problem.
            error_log('MDRRMO photo save failed: ' . $photoError->getMessage());
            $photoPathForDb = null;
            $savedPhotoAbsolute = null;
        }
    }

    // --------------------------------------------------
    // 8. INSERT EMERGENCY REPORT
    // --------------------------------------------------

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            photo_path,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            :photo_path,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, status, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type'   => $emergencyType,
        ':latitude'         => $latitude,
        ':longitude'        => $longitude,
        ':gps_accuracy'     => $accuracy,
        ':geom_longitude'   => $longitude,
        ':geom_latitude'    => $latitude,
        ':description'      => $description,
        ':persons_affected' => $personsAffected,
        ':photo_path'       => $photoPathForDb,
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException('The database did not return the newly created incident.');
    }

    // --------------------------------------------------
    // 9. SUCCESS RESPONSE
    // --------------------------------------------------

    $incidentId = (int)$incident['incident_id'];

    respond(201, [
        'success'     => true,
        'message'     => 'Report saved successfully.',
        'incident_id' => $incidentId,
        'reference'   => 'INC-' . $incidentId,
        'status'      => $incident['status'],
        'reported_at' => $incident['reported_at'],
        'photo_saved' => $photoSaved,
        'photo_path'  => $photoPathForDb,
    ]);

} catch (Throwable $e) {

    // Remove the orphaned photo if the database insert failed.
    if ($savedPhotoAbsolute !== null && is_file($savedPhotoAbsolute)) {
        @unlink($savedPhotoAbsolute);
    }

    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.',
    ]);
}
