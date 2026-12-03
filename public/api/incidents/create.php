
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON and FormData requests.
 * Saves emergency reports into public.emergency_incidents.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-api-vy46.onrender.com/api/incidents/create.php');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');
header('Vary: Origin');

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser CORS preflight.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only POST is allowed.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {

    /*
     * Database connection.
     * Assumes this structure:
     *
     * project/
     * ├── api/
     * │   └── incidents/
     * │       └── create.php
     * └── src/
     *     └── db_connection.php
     */
    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    /*
     * Accept both JSON and FormData.
     */
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {

        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);

        if (!is_array($input)) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {
        $input = $_POST;
    }

    /*
     * Read submitted fields.
     */
    $emergencyType = trim(
        (string)($input['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($input['description'] ?? '')
    );

    $personsRaw = $input['persons_affected'] ?? null;
    $latitudeRaw = $input['latitude'] ?? null;
    $longitudeRaw = $input['longitude'] ?? null;
    $accuracyRaw = $input['gps_accuracy'] ?? null;

    /*
     * Validate emergency type.
     */
    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    /*
     * Validate description.
     */
    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    /*
     * Validate persons affected.
     */
    if (
        $personsRaw === null ||
        filter_var((string)$personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    /*
     * Validate GPS coordinates.
     */
    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    /*
     * Validate optional GPS accuracy.
     */
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * Validate optional uploaded photo.
     *
     * NOTE: This validates the photo but does not save it.
     * Separate file storage is required to retain uploaded photos.
     */
    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed. Please try again.'
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    /*
     * Connect to PostgreSQL.
     */
    $pdo = getDatabaseConnection();

    /*
     * Insert emergency report.
     *
     * Longitude comes first, followed by latitude,
     * when creating the PostGIS point.
     */
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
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
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the created incident.'
        );
    }

    /*
     * Return success only after the database insert succeeds.
     * Include both top-level and nested incident details.
     */
    $incidentId = (int)$incident['incident_id'];

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'data' => [
            'incident_id' => $incidentId,
            'reported_at' => $incident['reported_at']
        ]
    ]);

} catch (Throwable $e) {

    // Detailed errors are saved in Render logs.
    error_log(
        'MDRRMO API Error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save emergency report. Please check the server logs.'
    ]);
}
