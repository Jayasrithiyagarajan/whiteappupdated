<?php
/**
 * Rules for documents uploaded on the job details page (used by upload_documents.php and by the upload dialog).
 * One file is sent per request, so the NUMBER of files is not limited by PHP (max_file_uploads / max_input_vars);
 * only the size of a single file is (upload_max_filesize / post_max_size).
 */

/** allowed extension => [kind, magic-byte signatures] */
function doc_upload_types(): array
{
    return [
        'jpg'  => ['image',   ["\xFF\xD8\xFF"]],
        'jpeg' => ['image',   ["\xFF\xD8\xFF"]],
        'png'  => ['image',   ["\x89PNG\r\n\x1A\n"]],
        'pdf'  => ['pdf',     ["%PDF"]],
        'zip'  => ['archive', ["PK\x03\x04", "PK\x05\x06"]],
        'rar'  => ['archive', ["Rar!\x1A\x07"]],
        '7z'   => ['archive', ["7z\xBC\xAF\x27\x1C"]],
    ];
}

const DOC_MAX_BYTES_NORMAL  = 20 * 1024 * 1024;     // jpg / png / pdf
const DOC_MAX_BYTES_ARCHIVE = 500 * 1024 * 1024;    // zip / rar / 7z (still capped by the server's php.ini)

/** "40M" / "2G" / "512K" -> bytes */
function doc_ini_bytes(string $v): int
{
    $v = trim($v);
    if ($v === '') return 0;
    $n = (float)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        // no break
        case 'm': $n *= 1024;
        // no break
        case 'k': $n *= 1024;
    }
    return (int)$n;
}

/** The biggest single file the server will really accept (php.ini upload_max_filesize / post_max_size). */
function doc_server_limit(): int
{
    $u = doc_ini_bytes((string)ini_get('upload_max_filesize'));
    $p = doc_ini_bytes((string)ini_get('post_max_size'));
    $lim = array_filter([$u, $p], function ($x) { return $x > 0; });
    return $lim ? min($lim) : PHP_INT_MAX;
}

function doc_limit_for(string $kind): int
{
    $cap = ($kind === 'archive') ? DOC_MAX_BYTES_ARCHIVE : DOC_MAX_BYTES_NORMAL;
    return (int)min($cap, doc_server_limit());
}

/** Limits to hand to the browser. */
function doc_upload_limits_for_js(): array
{
    return [
        'normal'  => doc_limit_for('image'),
        'archive' => doc_limit_for('archive'),
        'exts'    => array_keys(doc_upload_types()),
    ];
}
