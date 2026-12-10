<?php
/**
 * @Plugin Name: SLiMS Copy (Multi-Server Search)
 * Description: Plugin untuk menyalin data katalog dari sesama SLiMS secara paralel dan aman
 * Version: 1.1.0
 * Author: Ruang Perpustakaan
 * Author URI: https://ruangperpustakaan.com
 */

use SLiMS\Filesystems\Storage;

defined('INDEX_AUTH') OR die('Direct access not allowed!');

// IP based access & session validation
require LIB . 'ip_based_access.inc.php';
do_checkIP('smc');
do_checkIP('smc-bibliography');

require SB . 'admin/default/session.inc.php';
require SB . 'admin/default/session_check.inc.php';

$can_read  = utility::havePrivilege('bibliography', 'r');
$can_write = utility::havePrivilege('bibliography', 'w');

if (!$can_read) {
    die('<div class="errorBox">' . __('You are not authorized to view this section') . '</div>');
}

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

require SIMBIO . 'simbio_GUI/table/simbio_table.inc.php';
require SIMBIO . 'simbio_GUI/paging/simbio_paging.inc.php';
require SIMBIO . 'simbio_DB/simbio_dbop.inc.php';
require MDLBS . 'system/biblio_indexer.inc.php';

if (!function_exists('modsXMLsenayan')) {
    if (file_exists(LIB . 'modsxmlsenayan.inc.php')) {
        require LIB . 'modsxmlsenayan.inc.php';
    } else {
        $fallback = __DIR__ . '/../../lib/modsxmlsenayan.inc.php';
        if (file_exists($fallback)) {
            require $fallback;
        }
    }
}

// =============================================================================
// 1. CSRF & SAFE HELPERS
// =============================================================================
if (empty($_SESSION['slims_copy_csrf'])) {
    $_SESSION['slims_copy_csrf'] = bin2hex(random_bytes(32));
}
$sc_csrf_token = $_SESSION['slims_copy_csrf'];

if (!function_exists('scEsc')) {
    function scEsc($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('scVerifyCsrf')) {
    function scVerifyCsrf($token): bool
    {
        if (empty($_SESSION['slims_copy_csrf']) || !is_string($token) || $token === '') {
            return false;
        }
        return hash_equals($_SESSION['slims_copy_csrf'], $token);
    }
}

if (!function_exists('scCleanUrl')) {
    function scCleanUrl(string $url): ?string
    {
        $raw = trim($url);
        if ($raw === '' || !filter_var($raw, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($raw);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        $path = preg_replace('#/index\.php$#i', '', $path);
        $path = '/' . ltrim((string)$path, '/');
        if (substr($path, -1) !== '/') {
            $path .= '/';
        }
        $port = isset($parts['port']) ? (':' . (int)$parts['port']) : '';
        return $scheme . '://' . $parts['host'] . $port . $path;
    }
}

if (!function_exists('scApplyCurlDefaults')) {
    function scApplyCurlDefaults($ch, int $timeout, int $maxBytes): void
    {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_USERAGENT, 'SLiMS-Copy/1.1');
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
        } elseif (defined('CURLOPT_REDIR_PROTOCOLS')) {
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        // Guard response body size
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, static function ($resource, $dlTotal, $dlNow) use ($maxBytes): int {
            return ($dlNow > $maxBytes) ? 1 : 0;
        });
    }
}

if (!function_exists('scFetchUrl')) {
    function scFetchUrl(string $url, int $timeout = 8, int $maxBytes = 2097152): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Ekstensi PHP cURL tidak aktif'];
        }
        $ch = curl_init($url);
        if (!$ch) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Gagal inisialisasi cURL'];
        }
        scApplyCurlDefaults($ch, $timeout, $maxBytes);
        $body = curl_exec($ch);
        $errNo = curl_errno($ch);
        $errMsg = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $errNo !== 0) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => $errMsg ?: 'Koneksi gagal'];
        }
        return [
            'ok'     => ($status >= 200 && $status < 300),
            'status' => $status,
            'body'   => (string)$body,
            'error'  => ($status >= 200 && $status < 300) ? '' : ('HTTP ' . $status),
        ];
    }
}

if (!function_exists('scFetchMulti')) {
    function scFetchMulti(array $urlMap, int $timeout = 6, int $maxBytes = 2097152): array
    {
        $results = [];
        if (empty($urlMap)) {
            return $results;
        }
        if (!function_exists('curl_multi_init')) {
            foreach ($urlMap as $key => $url) {
                $results[$key] = scFetchUrl($url, $timeout, $maxBytes);
            }
            return $results;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($urlMap as $key => $url) {
            $ch = curl_init($url);
            if ($ch) {
                scApplyCurlDefaults($ch, $timeout, $maxBytes);
                curl_multi_add_handle($mh, $ch);
                $handles[$key] = $ch;
            } else {
                $results[$key] = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Gagal inisialisasi cURL'];
            }
        }

        do {
            $execStatus = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.5);
            }
        } while ($active && $execStatus === CURLM_OK);

        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $errNo = curl_errno($ch);
            $errMsg = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($body === null || $body === false || $errNo !== 0) {
                $results[$key] = ['ok' => false, 'status' => $status, 'body' => '', 'error' => $errMsg ?: 'Timeout / koneksi gagal'];
            } else {
                $results[$key] = [
                    'ok'     => ($status >= 200 && $status < 300),
                    'status' => $status,
                    'body'   => (string)$body,
                    'error'  => ($status >= 200 && $status < 300) ? '' : ('HTTP ' . $status),
                ];
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    }
}

if (!function_exists('scSanitizeCoverFilename')) {
    function scSanitizeCoverFilename(string $raw): ?string
    {
        $base = basename(str_replace('\\', '/', trim($raw)));
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $ext = strtolower(pathinfo((string)$clean, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return null;
        }
        $stem = pathinfo((string)$clean, PATHINFO_FILENAME);
        $stem = trim((string)$stem, '._-');
        if ($stem === '') {
            $stem = 'cover_' . substr(md5((string)$raw), 0, 8);
        }
        $maxStem = 100 - (strlen($ext) + 1);
        if (strlen($stem) > $maxStem) {
            $stem = substr($stem, 0, $maxStem);
        }
        return $stem . '.' . $ext;
    }
}

if (!function_exists('scDownloadCover')) {
    function scDownloadCover($remoteUrls, $storage, string $safeFilename): bool
    {
        $urls = is_array($remoteUrls) ? $remoteUrls : [$remoteUrls];
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $targetPath = 'docs/' . ltrim($safeFilename, '/\\');

        foreach ($urls as $remoteUrl) {
            if (!is_string($remoteUrl) || $remoteUrl === '') {
                continue;
            }

            $res = scFetchUrl($remoteUrl, 10, 5242880);
            if (empty($res['ok']) || $res['status'] !== 200 || $res['body'] === '') {
                continue;
            }

            $detectedMime = '';
            if (class_exists('finfo')) {
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $detectedMime = strtolower((string)$finfo->buffer($res['body']));
            } elseif (function_exists('getimagesizefromstring')) {
                $info = @getimagesizefromstring($res['body']);
                $detectedMime = strtolower((string)($info['mime'] ?? ''));
            }

            if ($detectedMime === '' || !in_array($detectedMime, $allowedMimes, true)) {
                continue;
            }

            try {
                // Storage::images()->put() di SLiMS 9 Flysystem mengembalikan void/null
                $storage->put($targetPath, $res['body']);
                if (method_exists($storage, 'isExists')) {
                    if ($storage->isExists($targetPath)) {
                        return true;
                    }
                    continue;
                }
                return true;
            } catch (\Throwable $e) {
                continue;
            }
        }

        return false;
    }
}

if (!function_exists('scParseModsXml')) {
    function scParseModsXml(string $xmlBody): ?array
    {
        $trimmed = trim($xmlBody);
        if ($trimmed === '' || strpos($trimmed, '<') !== 0 || !function_exists('modsXMLsenayan')) {
            return null;
        }
        $data = null;
        $prevErr = libxml_use_internal_errors(true);
        try {
            $parsed = @modsXMLsenayan($trimmed, 'string');
            if (is_array($parsed) && isset($parsed['records']) && is_array($parsed['records'])) {
                $data = $parsed;
            }
        } catch (\Throwable $t) {
            $data = null;
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prevErr);
        return $data;
    }
}

if (!function_exists('scMapSubjectType')) {
    function scMapSubjectType(string $rawType): string
    {
        $norm = strtolower(trim($rawType));
        $map = [
            'temporal'   => 'tm',
            'genre'      => 'gr',
            'occupation' => 'oc',
            'geographic' => 'g',
            'name'       => 'n',
            'topical'    => 't',
        ];
        return $map[$norm] ?? 't';
    }
}

if (!function_exists('scCut')) {
    function scCut($value, int $maxLen): string
    {
        $clean = trim((string)($value ?? ''));
        if ($clean === '') {
            return '';
        }
        return mb_substr($clean, 0, $maxLen, 'UTF-8');
    }
}

// =============================================================================
// 2. LOAD SERVER LIST
// =============================================================================
$sysconf['p2pserver'] = [];
$server_list_file = __DIR__ . '/server_list.inc.php';
if (file_exists($server_list_file)) {
    include $server_list_file;
    if (isset($sysconf['marc_XML_source']) && is_array($sysconf['marc_XML_source'])) {
        foreach ($sysconf['marc_XML_source'] as $idx => $srv) {
            $cleanUri = scCleanUrl((string)($srv['uri'] ?? ''));
            if ($cleanUri !== null) {
                $sysconf['p2pserver'][$idx] = [
                    'id'   => $idx,
                    'uri'  => $cleanUri,
                    'name' => trim((string)($srv['desc'] ?? $cleanUri)),
                ];
            }
        }
    }
}

// Build canonical form action URL safely
$scSelf = $_SERVER['PHP_SELF'] ?? 'plugin_container.php';
$scQuery = [];
if (!empty($_GET['mod']) && !is_array($_GET['mod'])) {
    $scQuery['mod'] = trim((string)$_GET['mod']);
}
if (!empty($_GET['id']) && !is_array($_GET['id'])) {
    $scQuery['id'] = trim((string)$_GET['id']);
}
$formActionUrl = $scSelf . (!empty($scQuery) ? ('?' . http_build_query($scQuery)) : '');

$results_html = '';
$msg_box = '';
$currentKeyword = '';

// =============================================================================
// 3. PROSES SIMPAN (SAVE SELECTED CATALOGS)
// =============================================================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'save') {
    if (!$can_write) {
        $msg_box = '<div class="alert alert-danger">Akses ditolak: Anda tidak memiliki hak akses tulis pada modul bibliografi.</div>';
    } elseif (!scVerifyCsrf($_POST['csrf_token'] ?? '')) {
        $msg_box = '<div class="alert alert-danger">Token keamanan tidak valid atau sesi kedaluwarsa. Muat ulang halaman lalu coba kembali.</div>';
    } elseif (empty($_POST['p2precord']) || !is_array($_POST['p2precord'])) {
        $msg_box = '<div class="alert alert-warning">Pilih minimal satu judul buku untuk disimpan.</div>';
    } else {
        @set_time_limit(120);
        require_once MDLBS . 'bibliography/biblio_utils.inc.php';

        $selected = array_slice(array_values(array_unique(array_map('strval', $_POST['p2precord']))), 0, 50);
        $detailUrls = [];
        $targets = [];

        foreach ($selected as $composite) {
            $parts = explode('|', $composite, 2);
            if (count($parts) < 2) {
                continue;
            }
            $serverIdx = $parts[0];
            $bookId = trim($parts[1]);
            if ($bookId === '' || !isset($sysconf['p2pserver'][$serverIdx])) {
                continue;
            }
            $targetUri = $sysconf['p2pserver'][$serverIdx]['uri'];
            $key = $serverIdx . '|' . $bookId;
            $detailUrls[$key] = $targetUri . 'index.php?p=show_detail&inXML=true&id=' . urlencode($bookId);
            $targets[$key] = ['server_uri' => $targetUri, 'book_id' => $bookId];
        }

        $responses = scFetchMulti($detailUrls, 8);
        $count = 0;
        $failed = 0;

        $gmd_cache = [];
        $publ_cache = [];
        $place_cache = [];
        $lang_cache = [];
        $author_cache = [];
        $subject_cache = [];

        $sql_op = new simbio_dbop($dbs);
        $indexer = new biblio_indexer($dbs);
        $stmtAuthor = $dbs->prepare('INSERT IGNORE INTO biblio_author (biblio_id, author_id, level) VALUES (?, ?, ?)');
        $stmtTopic  = $dbs->prepare('INSERT IGNORE INTO biblio_topic (biblio_id, topic_id, level) VALUES (?, ?, ?)');

        foreach ($targets as $key => $meta) {
            $resp = $responses[$key] ?? ['ok' => false, 'body' => ''];
            if (empty($resp['ok'])) {
                $failed++;
                continue;
            }
            $data = scParseModsXml($resp['body']);
            if (!$data || empty($data['records'][0]) || !is_array($data['records'][0])) {
                $failed++;
                continue;
            }

            $rec = $data['records'][0];
            $titleClean = trim((string)($rec['title'] ?? ''));
            if ($titleClean === '') {
                $failed++;
                continue;
            }

            $langName = trim((string)($rec['language']['name'] ?? ''));
            $langId = ($langName !== '')
                ? (string)utility::getID($dbs, 'mst_language', 'language_id', 'language_name', $langName, $lang_cache)
                : 'en';
            $langId = scCut($langId !== '' ? $langId : 'en', 5);

            $biblio = [
                'title'            => $dbs->escape_string($titleClean),
                'sor'              => $dbs->escape_string(scCut($rec['sor'] ?? '', 200)),
                'edition'          => $dbs->escape_string(scCut($rec['edition'] ?? '', 50)),
                'isbn_issn'        => $dbs->escape_string(scCut($rec['isbn_issn'] ?? '', 32)),
                'publish_year'     => $dbs->escape_string(scCut($rec['publish_year'] ?? '', 20)),
                'collation'        => $dbs->escape_string(scCut($rec['collation'] ?? '', 100)),
                'series_title'     => $dbs->escape_string(scCut($rec['series_title'] ?? '', 200)),
                'call_number'      => $dbs->escape_string(scCut($rec['call_number'] ?? '', 50)),
                'classification'   => $dbs->escape_string(scCut($rec['classification'] ?? '', 40)),
                'notes'            => $dbs->escape_string(trim((string)($rec['notes'] ?? ''))),
                'gmd_id'           => (int)utility::getID($dbs, 'mst_gmd', 'gmd_id', 'gmd_name', trim((string)($rec['gmd'] ?? '')) ?: 'Text', $gmd_cache),
                'publisher_id'     => (int)utility::getID($dbs, 'mst_publisher', 'publisher_id', 'publisher_name', trim((string)($rec['publisher'] ?? '')) ?: '-', $publ_cache),
                'publish_place_id' => (int)utility::getID($dbs, 'mst_place', 'place_id', 'place_name', trim((string)($rec['publish_place'] ?? '')) ?: '-', $place_cache),
                'language_id'      => $dbs->escape_string($langId),
                'source'           => 'SLiMSCopy',
                'frequency_id'     => 0,
                'opac_hide'        => 0,
                'promoted'         => 0,
                'input_date'       => date('Y-m-d H:i:s'),
                'last_update'      => date('Y-m-d H:i:s'),
                'uid'              => (int)($_SESSION['uid'] ?? 1),
            ];

            if (!empty($rec['image'])) {
                $safeImg = scSanitizeCoverFilename((string)$rec['image']);
                if ($safeImg !== null) {
                    $relImgPath = ltrim(str_replace('\\', '/', (string)$rec['image']), '/');
                    $encodedImgPath = implode('/', array_map('rawurlencode', explode('/', $relImgPath)));
                    $coverCandidates = [
                        $meta['server_uri'] . 'images/docs/' . $encodedImgPath,
                        $meta['server_uri'] . 'lib/minigalnano/createthumb.php?width=600&filename=' . rawurlencode('images/docs/' . $relImgPath),
                    ];
                    if (scDownloadCover($coverCandidates, Storage::images(), $safeImg)) {
                        $biblio['image'] = $dbs->escape_string($safeImg);
                    }
                }
            }

            if ($sql_op->insert('biblio', $biblio)) {
                $newId = (int)$sql_op->insert_id;
                $count++;

                if ($stmtAuthor && !empty($rec['authors']) && is_array($rec['authors'])) {
                    foreach ($rec['authors'] as $au) {
                        $auName = trim((string)($au['name'] ?? ''));
                        if ($auName === '') {
                            continue;
                        }
                        $auTypeRaw = strtolower(substr(trim((string)($au['author_type'] ?? 'p')), 0, 1));
                        $auType = in_array($auTypeRaw, ['p', 'o', 'c'], true) ? $auTypeRaw : 'p';
                        $auLevel = max(1, (int)($au['level'] ?? 1));
                        $aid = (int)getAuthorID($auName, $auType, $author_cache);
                        if ($aid > 0) {
                            $stmtAuthor->bind_param('iii', $newId, $aid, $auLevel);
                            $stmtAuthor->execute();
                        }
                    }
                }

                if ($stmtTopic && !empty($rec['subjects']) && is_array($rec['subjects'])) {
                    foreach ($rec['subjects'] as $subj) {
                        $term = trim((string)($subj['term'] ?? ''));
                        if ($term === '') {
                            continue;
                        }
                        $subjType = scMapSubjectType((string)($subj['term_type'] ?? 'topical'));
                        $sid = (int)getSubjectID($term, $subjType, $subject_cache);
                        if ($sid > 0) {
                            $level = 1;
                            $stmtTopic->bind_param('iii', $newId, $sid, $level);
                            $stmtTopic->execute();
                        }
                    }
                }

                $indexer->makeIndex($newId);
            } else {
                $failed++;
            }
        }

        if ($stmtAuthor) {
            $stmtAuthor->close();
        }
        if ($stmtTopic) {
            $stmtTopic->close();
        }

        if ($count > 0 && $failed === 0) {
            $msg_box = '<div class="alert alert-success">Berhasil menyalin <strong>' . $count . '</strong> katalog buku ke bibliografi lokal.</div>';
        } elseif ($count > 0 && $failed > 0) {
            $msg_box = '<div class="alert alert-warning">Berhasil menyalin <strong>' . $count . '</strong> katalog buku, <strong>' . $failed . '</strong> gagal diproses.</div>';
        } else {
            $msg_box = '<div class="alert alert-danger">Gagal menyalin data katalog terpilih ke basis data lokal.</div>';
        }
    }
}

// =============================================================================
// 4. PROSES CARI (PARALLEL MULTI-SERVER SEARCH)
// =============================================================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'search') {
    if (!scVerifyCsrf($_POST['csrf_token'] ?? '')) {
        $msg_box = '<div class="alert alert-danger">Token keamanan tidak valid atau sesi kedaluwarsa. Muat ulang halaman lalu coba kembali.</div>';
    } else {
        $rawKw = !is_array($_POST['keywords'] ?? '') ? trim((string)($_POST['keywords'] ?? '')) : '';
        $currentKeyword = mb_substr($rawKw, 0, 150, 'UTF-8');

        if ($currentKeyword === '') {
            $msg_box = '<div class="alert alert-warning">Masukkan kata kunci judul, pengarang, atau ISBN terlebih dahulu.</div>';
        } elseif (empty($sysconf['p2pserver'])) {
            $msg_box = '<div class="alert alert-warning">Daftar server target di <code>server_list.inc.php</code> masih kosong atau tidak valid.</div>';
        } else {
            @set_time_limit(60);
            $encodedKw = urlencode($currentKeyword);
            $searchUrls = [];
            foreach ($sysconf['p2pserver'] as $idx => $srv) {
                $searchUrls[$idx] = $srv['uri'] . 'index.php?resultXML=true&search=Search&keywords=' . $encodedKw;
            }

            $responses = scFetchMulti($searchUrls, 6);

            $total_found_global = 0;
            $html_found = '';
            $html_empty = '';

            foreach ($sysconf['p2pserver'] as $idx => $srv) {
                $server_url  = $srv['uri'];
                $server_name = $srv['name'];
                $resp = $responses[$idx] ?? ['ok' => false, 'body' => '', 'error' => 'Tidak merespons'];

                $data = $resp['ok'] ? scParseModsXml($resp['body']) : null;
                $records = ($data && !empty($data['records']) && is_array($data['records'])) ? $data['records'] : [];
                $count_rec = count($records);
                $found_in_this_server = ($count_rec > 0);

                if ($found_in_this_server) {
                    $total_found_global += $count_rec;
                    $header_class = 'bg-info';
                    $border_class = 'border-info';
                    $badge = '<span class="badge badge-light text-dark">' . $count_rec . ' Buku</span>';
                } elseif (empty($resp['ok'])) {
                    $header_class = 'bg-secondary';
                    $border_class = 'border-secondary';
                    $badge = '<span class="badge badge-warning text-dark">Timeout / Gagal</span>';
                } else {
                    $header_class = 'bg-secondary';
                    $border_class = 'border-secondary';
                    $badge = '<span class="badge badge-dark">0</span>';
                }

                $server_card_html = '<div class="card mt-3 mb-3 ' . $border_class . '">';
                $server_card_html .= '<div class="card-header ' . $header_class . ' text-white d-flex justify-content-between align-items-center">'
                    . '<div><strong><i class="fa fa-university"></i> ' . scEsc($server_name) . '</strong> '
                    . '<small class="text-white-50 ml-2">' . scEsc($server_url) . '</small></div>'
                    . $badge
                    . '</div>';
                $server_card_html .= '<div class="card-body p-0">';

                if ($found_in_this_server) {
                    $table = new simbio_table();
                    $table->table_attr = 'class="s-table table table-striped table-hover mb-0"';
                    $table->setHeader($can_write ? ['Pilih', 'Cover', 'Judul', 'Detail'] : ['Cover', 'Judul', 'Detail']);

                    foreach ($records as $rec) {
                        $recId = trim((string)($rec['id'] ?? ''));
                        $composite_val = $idx . '|' . $recId;
                        $cb = '<input type="checkbox" name="p2precord[]" value="' . scEsc($composite_val) . '" style="transform: scale(1.35);">';

                        $safeImgName = !empty($rec['image']) ? scSanitizeCoverFilename((string)$rec['image']) : null;
                        if ($safeImgName !== null) {
                            $imgSrc = $server_url . 'lib/minigalnano/createthumb.php?filename=' . rawurlencode('images/docs/' . ltrim((string)$rec['image'], '/')) . '&width=60';
                            $img = '<img src="' . scEsc($imgSrc) . '" loading="lazy" alt="Cover" style="width:48px; height:64px; object-fit:cover; border:1px solid #ddd; padding:2px; background:#fff;" onerror="this.style.display=\'none\'">';
                        } else {
                            $img = '<span class="text-muted small">-</span>';
                        }

                        $recTitle = trim((string)($rec['title'] ?? '-')) ?: '-';
                        $info = '<strong style="font-size:1.05em;">' . scEsc($recTitle) . '</strong>';
                        if (!empty($rec['authors'][0]['name'])) {
                            $info .= '<br><span class="text-muted">' . scEsc($rec['authors'][0]['name']) . '</span>';
                        }
                        if (!empty($rec['isbn_issn'])) {
                            $info .= '<br><small class="text-muted">ISBN/ISSN: ' . scEsc($rec['isbn_issn']) . '</small>';
                        }

                        $recPub   = trim((string)($rec['publisher'] ?? '-')) ?: '-';
                        $recYear  = trim((string)($rec['publish_year'] ?? '-')) ?: '-';
                        $recPlace = trim((string)($rec['publish_place'] ?? '-')) ?: '-';

                        $det = scEsc($recPub) . ' (' . scEsc($recYear) . ')<br><small>' . scEsc($recPlace) . '</small>';
                        if (!empty($rec['call_number'])) {
                            $det .= '<br><small class="text-muted">No. Panggil: ' . scEsc($rec['call_number']) . '</small>';
                        }

                        $rowCells = $can_write ? [$cb, $img, $info, $det] : [$img, $info, $det];
                        $table->appendTableRow($rowCells);
                    }
                    $server_card_html .= $table->printTable();
                } elseif (empty($resp['ok'])) {
                    $server_card_html .= '<div class="p-2 text-muted text-center small">Server tidak merespons (' . scEsc($resp['error']) . ').</div>';
                } else {
                    $server_card_html .= '<div class="p-2 text-muted text-center small">Tidak ada buku ditemukan.</div>';
                }

                $server_card_html .= '</div></div>';

                if ($found_in_this_server) {
                    $html_found .= $server_card_html;
                } else {
                    $html_empty .= $server_card_html;
                }
            }

            if ($total_found_global > 0) {
                $msg_box = '<div class="alert alert-info">Total ditemukan <strong>' . $total_found_global . '</strong> buku untuk kata kunci &ldquo;' . scEsc($currentKeyword) . '&rdquo;.</div>';
            } else {
                $msg_box = '<div class="alert alert-warning mt-3">Tidak ada buku ditemukan di server manapun.</div>';
            }

            if ($can_write) {
                $results_html = '<form method="post" action="' . scEsc($formActionUrl) . '">';
                $results_html .= '<input type="hidden" name="act" value="save">';
                $results_html .= '<input type="hidden" name="csrf_token" value="' . scEsc($sc_csrf_token) . '">';
                if ($total_found_global > 0) {
                    $results_html .= '<div class="p-3 bg-light sticky-top shadow-sm mb-3" style="z-index:99; border-bottom:1px solid #ccc; top:0;">'
                        . '<button type="submit" class="s-btn btn btn-success btn-lg shadow">'
                        . '<i class="fa fa-save"></i> Simpan Data Terpilih'
                        . '</button></div>';
                }
                $results_html .= $html_found;
                if ($html_found !== '' && $html_empty !== '') {
                    $results_html .= '<div class="text-center mt-4 mb-2"><span class="badge badge-secondary p-2">Server Tanpa Hasil</span></div>';
                }
                $results_html .= $html_empty . '</form>';
            } else {
                $results_html = $html_found;
                if ($html_found !== '' && $html_empty !== '') {
                    $results_html .= '<div class="text-center mt-4 mb-2"><span class="badge badge-secondary p-2">Server Tanpa Hasil</span></div>';
                }
                $results_html .= $html_empty;
            }
        }
    }
}
?>

<style>
    .card { border: 1px solid #ccc; border-radius: 4px; overflow: hidden; }
    .card-header { padding: 8px 15px; font-weight: bold; }
    .bg-info { background-color: #17a2b8 !important; }
    .bg-secondary { background-color: #e2e3e5 !important; color: #383d41 !important; border-color: #d6d8db; }
    .border-info { border-color: #17a2b8 !important; }
    .border-secondary { border-color: #e2e3e5 !important; }
    .text-white { color: #fff !important; }
    .text-white-50 { color: rgba(255,255,255,0.7) !important; }
</style>

<div class="menuBox">
    <div class="menuBoxInner biblioIcon">
        <div class="per_title"><h2>SLiMS Copy (Multi-Search)</h2></div>

        <?php echo $msg_box; ?>

        <div class="sub_section">
            <form action="<?php echo scEsc($formActionUrl); ?>" method="post" class="form-inline">
                <input type="hidden" name="act" value="search">
                <input type="hidden" name="csrf_token" value="<?php echo scEsc($sc_csrf_token); ?>">
                <label for="scKeywords" class="mr-2">Kata Kunci:</label>
                <input id="scKeywords" type="text" name="keywords" class="form-control" style="width:300px;" maxlength="150" value="<?php echo scEsc($currentKeyword); ?>" required placeholder="Ketik judul buku...">
                <button type="submit" class="btn btn-primary ml-2">Cari di Semua Server</button>
            </form>
        </div>

        <div class="mt-3">
            <?php echo $results_html; ?>
        </div>
    </div>
</div>
