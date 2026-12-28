<?php
// Web entry of the license signing service (see ../config.example.php for the installation).
ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $signedLicense = dirname(__DIR__) . '/src/SignedLicense.php';
    require is_file($signedLicense) ? $signedLicense : dirname(__DIR__, 3) . '/src/SignedLicense.php'; // the latter in the shop's repository
    require dirname(__DIR__) . '/src/LicenseSigner.php';
    $config = require getenv('LICENSE_SIGNER_CONFIG') ?: dirname(__DIR__, 2) . '/config.php';
    [$status, $answer] = (new LicenseSigner($config))->handle(
        (string)($_SERVER['REQUEST_METHOD'] ?? ''),
        (string)($_SERVER['HTTP_X_LICENSE_TOKEN'] ?? ''),
        (string)file_get_contents('php://input', false, null, 0, 16384)
    );
} catch (Throwable $e) {
    error_log('license-signer: ' . get_class($e) . ': ' . $e->getMessage());
    [$status, $answer] = [503, ['error' => ['code' => 'not_ready']]];
}
http_response_code($status);
echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
