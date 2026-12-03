<?php
declare(strict_types=1);

/**
 * MDRRMO Incident List API
 *
 * Endpoint:
 * GET /api/incidents/list.php
 *
 * Database:
 * public.emergency_incidents
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Return a JSON response and stop execution.
 */
function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/**
 * Handle CORS preflight.
 */
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Allow GET requests only.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

try {
    /**
     * Load database connection.
     *
     * Runtime structure:
     * /var/www/html/api/incidents/list.php
     * /var/www/src/db_connection.php
     */
    $databaseFile = __DIR__ . '/../../../src/db_connection.php';

    if (!is_file($databaseFile)) {
        throw new RuntimeException(
            'Database connection file not found: ' . $databaseFile
        );
    }

    if (!is_readable($databaseFile)) {
        throw new RuntimeException(
            'Database connection file is not readable.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() was not found in db_connection.php.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a PDO instance.'
        );
    }

    /**
     * Build SQL query.
     *
     * IMPORTANT:
     * This assumes the table and columns below
     * actually exist in your Render PostgreSQL database.
     */
    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    /**
     * Optional status filter.
     */
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    /**
     * Optional emergency type filter.
     */
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    /**
     * Validate result limit.
     */
    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    /**
     * Execute query.
     */
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /**
     * Convert numeric fields for JSON output.
     */
    foreach ($incidents as &$incident) {
        if (isset($incident['incident_id'])) {
            $incident['incident_id'] = (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] = (float) $incident[$field];
            }
        }
    }

    unset($incident);

    /**
     * Successful response.
     */
    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    /**
     * Record technical error in Render logs.
     */
    error_log(
        'MDRRMO incident list API error: ' . $e->getMessage()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check Render server logs.'
    ]);
}
