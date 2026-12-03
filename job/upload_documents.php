<?php
/**
 * Upload ONE document of a job (the upload dialog sends the files one after another).
 * POST (multipart): project_no, document (the file), doc_name (optional), batch_at (optional, see below)
 * Returns JSON {success, message, uploaded_at, doc_id}.
 *
 * Every file is stored as its own row in `documents` (file_1 only), so the number of files per job is unlimited.
 * Allowed: jpg, jpeg, png, pdf, zip, rar, 7z  (type is checked by extension AND by the file's first bytes).
 * batch_at: the uploaded_at returned for the first file of a batch; later files of that batch reuse it so that the
 *           page can list a batch together, in the order the files were chosen.
 */
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', 0);

function out(array $p, int $code = 200) { http_response_code($code); echo json_encode($p); exit; }

if (session_status() === PHP_SESSION_NONE) { session_start(); }
include_once '../file/config.php';
include_once __DIR__ . '/doc_names.php';
include_once __DIR__ . '/doc_upload_config.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['success' => false, 'message' => 'Invalid request method'], 405);

// A body larger than post_max_size arrives completely empty - say so instead of "project number is required"
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    out(['success' => false, 'message' => 'The file is larger than the server allows (post_max_size = ' . ini_get('post_max_size') . ').']);
}

if (empty($_SESSION['username'])) {
    out(['success' => false, 'expired' => true, 'message' => 'Your login session has expired. Please log in again.'], 401);
}
if (!in_array($_SESSION['role'] ?? '', ['inspector', 'admin'], true)) {
    out(['success' => false, 'message' => 'Only inspectors and admins can upload documents.'], 403);
}

$project_no = trim((string)($_POST['project_no'] ?? ''));
if ($project_no === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $project_no)) {
    out(['success' => false, 'message' => 'Project number is missing or invalid.']);
}

if (!isset($_FILES['document'])) out(['success' => false, 'message' => 'No file received.']);
$f = $_FILES['document'];
$origName = (string)$f['name'];

if ((int)$f['error'] !== UPLOAD_ERR_OK) {
    switch ((int)$f['error']) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            $msg = 'is larger than the server allows (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').'; break;
        case UPLOAD_ERR_PARTIAL:
            $msg = 'was only partly uploaded. Please try again.'; break;
        case UPLOAD_ERR_NO_FILE:
            $msg = 'was not received.'; break;
        default:
            $msg = 'could not be stored on the server (error ' . (int)$f['error'] . ').';
    }
    out(['success' => false, 'message' => "$origName $msg"]);
}

// ---- type: extension + magic bytes ----
$types = doc_upload_types();
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    out(['success' => false, 'message' => "$origName: file type .$ext is not allowed (allowed: " . implode(', ', array_keys($types)) . ').']);
}
list($kind, $signatures) = $types[$ext];

$fh = @fopen($f['tmp_name'], 'rb');
$head = $fh ? (string)fread($fh, 16) : '';
if ($fh) fclose($fh);
$okSig = false;
foreach ($signatures as $sig) { if (strncmp($head, $sig, strlen($sig)) === 0) { $okSig = true; break; } }
if (!$okSig) out(['success' => false, 'message' => "$origName: the content does not look like a real ." . $ext . ' file.']);

// ---- size ----
$limit = doc_limit_for($kind);
if ((int)$f['size'] > $limit) {
    out(['success' => false, 'message' => "$origName is too large (" . round($f['size'] / 1048576, 1) . ' MB). Maximum for .' . $ext . ' is ' . floor($limit / 1048576) . ' MB.']);
}

// ---- store ----
$uploadDir = __DIR__ . '/../uploads/' . $project_no . '/';
if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
    out(['success' => false, 'message' => 'Failed to create the upload folder.']);
}
$base = preg_replace('/[^a-zA-Z0-9\-_]/', '', pathinfo($origName, PATHINFO_FILENAME));
$base = $base === '' ? 'file' : substr($base, 0, 60);
$stored = $base . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
if (!move_uploaded_file($f['tmp_name'], $uploadDir . $stored)) {
    out(['success' => false, 'message' => "Failed to store $origName."]);
}

// ---- database ----
try {
    ensure_doc_name_columns($conn);
    $docName = clean_doc_name($_POST['doc_name'] ?? '');
    $uploadedBy = $_SESSION['role'];

    $batchAt = (string)($_POST['batch_at'] ?? '');
    $ts = (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $batchAt)) ? strtotime($batchAt) : false;
    if ($ts === false || $ts > time() + 60 || $ts < time() - 86400) $batchAt = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("INSERT INTO documents (project_no, file_1, original_filename_1, doc_name_1, uploaded_by, uploaded_at) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('ssssss', $project_no, $stored, $origName, $docName, $uploadedBy, $batchAt);
    if (!$stmt->execute()) throw new Exception($stmt->error);
    $id = (int)$stmt->insert_id;
    $stmt->close();
    out(['success' => true, 'message' => 'Uploaded', 'uploaded_at' => $batchAt, 'doc_id' => $id]);
} catch (Throwable $e) {
    @unlink($uploadDir . $stored);      // no orphan file when the database refused the row
    error_log('upload_documents: ' . $e->getMessage());
    out(['success' => false, 'message' => 'Database error while saving ' . $origName . '.']);
}
