<?php
/***************************************************************
* Extension: zipextract
*
* Unpacks a ZIP document into the folder it is stored in.
*
* Usage (relative to your SeedDMS webroot):
*
*   ext/zipextract/out/out.ZipExtract.php?documentid=123
*
* Requests handled by this one script:
*   GET  ?documentid=N          preview: what will be created/skipped
*   POST documentid=N, token    unpack, then redirect (POST/redirect/GET)
*   GET  ?documentid=N&r=...    result page
*
* The ZIP itself is kept. Everything is unpacked into a subfolder
* named after the ZIP document (setting "flat": into the ZIP's own
* folder instead). Every file becomes a document (name =
* file name without extension, like folderzip names its entries the
* other way round), every directory a subfolder. Existing subfolders
* of the same name are reused.
*
* Bootstrap is identical to folderzip / pdfmerge / SeedDMS's own
* out/*.php scripts, so only an authenticated user gets here. The
* page is plain HTML with its own stylesheet and no JavaScript, like
* dropfolderdelete.
***************************************************************/

if (!isset($settings))
	require_once("../../../inc/inc.Settings.php");
require_once("inc/inc.Utils.php");
require_once("inc/inc.LogInit.php");
require_once("inc/inc.Language.php");
require_once("inc/inc.Init.php");
require_once("inc/inc.Extension.php");
require_once("inc/inc.DBInit.php");
require_once("inc/inc.Authentication.php");
require_once("inc/inc.ClassUI.php");

if (!class_exists('SeedDMS_ExtZipExtract_Zip')) {
	require_once(__DIR__ . '/../class.zipextract.php');
}

/* ---------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------- */
function zx_h($s) {
	return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function zx_size($bytes) {
	$units = array('B', 'KB', 'MB', 'GB');
	$i = 0;
	$v = (float) $bytes;
	while ($v >= 1024 && $i < count($units) - 1) {
		$v /= 1024;
		$i++;
	}
	return ($i === 0 ? (string) (int) $v : number_format($v, 1, ',', '.')) . ' ' . $units[$i];
}

/** Bound to the SeedDMS session cookie and the encryption key, see dropfolderdelete. */
function zx_key($settings) {
	$sess = isset($_COOKIE['mydms_session']) ? (string) $_COOKIE['mydms_session'] : '';
	$key = isset($settings->_encryptionKey) ? (string) $settings->_encryptionKey : '';
	return $sess . '|' . $key . '|' . __FILE__;
}

function zx_token($user, $documentid, $settings) {
	return hash_hmac('sha256', 'zipextract|' . $user->getID() . '|' . $documentid, zx_key($settings));
}

function zx_log($msg, $error = false) {
	global $logger;
	if (isset($logger) && is_object($logger)) {
		$level = $error ? (defined('PEAR_LOG_ERR') ? PEAR_LOG_ERR : 3) : (defined('PEAR_LOG_INFO') ? PEAR_LOG_INFO : 6);
		$logger->log('zipextract: ' . $msg, $level);
	}
}

function zx_page_start($title) {
	header('Content-Type: text/html; charset=utf-8');
	header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'self'; base-uri 'none'");
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: no-store');
	echo "<!DOCTYPE html>\n<html lang=\"de\">\n<head>\n<meta charset=\"utf-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
		. "<title>" . zx_h($title) . "</title>\n"
		. "<link rel=\"stylesheet\" href=\"zipextract.css\">\n"
		. "</head>\n<body>\n<main>\n";
}

function zx_page_end() {
	echo "</main>\n</body>\n</html>\n";
	exit;
}

function zx_error($msg, $backurl, $status = 400) {
	http_response_code($status);
	zx_page_start('ZIP auspacken');
	echo '<h1>ZIP auspacken</h1>';
	echo '<p class="msg error">' . zx_h($msg) . '</p>';
	echo '<p><a class="btn" href="' . zx_h($backurl) . '">Zurück</a></p>';
	zx_page_end();
}

/** Result data travels in the redirect URL, signed so it cannot be faked. */
function zx_pack($data, $settings) {
	$json = json_encode($data, JSON_UNESCAPED_UNICODE);
	$b64 = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	return $b64 . '.' . substr(hash_hmac('sha256', $b64, zx_key($settings)), 0, 32);
}

function zx_unpack($s, $settings) {
	if (!is_string($s) || strpos($s, '.') === false) {
		return null;
	}
	list($b64, $sig) = explode('.', $s, 2);
	if (!hash_equals(substr(hash_hmac('sha256', $b64, zx_key($settings)), 0, 32), $sig)) {
		return null;
	}
	$data = json_decode(base64_decode(strtr($b64, '-_', '+/')), true);
	return is_array($data) ? $data : null;
}

/* ---------------------------------------------------------------
 * Context and permissions
 * ------------------------------------------------------------- */
$homeurl = '../../../out/out.ViewFolder.php' . (!empty($settings->_rootFolderID) ? '?folderid=' . (int) $settings->_rootFolderID : '');

if (!is_object($user) || $user->isGuest()) {
	zx_error('Der Gastzugang darf keine ZIP-Dateien auspacken.', $homeurl, 403);
}
if (!class_exists('ZipArchive')) {
	zx_error('Die PHP-Erweiterung zip (ZipArchive) ist auf diesem Server nicht installiert.', $homeurl, 500);
}

$documentid = isset($_REQUEST['documentid']) && is_numeric($_REQUEST['documentid']) ? (int) $_REQUEST['documentid'] : 0;
$document = $documentid > 0 ? $dms->getDocument($documentid) : null;
if (!is_object($document)) {
	zx_error(getMLText('invalid_doc_id'), $homeurl, 404);
}
$folder = $document->getFolder();
$folderurl = '../../../out/out.ViewFolder.php?folderid=' . $folder->getID();

if ($document->getAccessMode($user) < M_READ) {
	zx_error(getMLText('access_denied'), $folderurl, 403);
}
if ($folder->getAccessMode($user) < M_READWRITE) {
	zx_error('Sie haben keine Schreibrechte im Ordner "' . $folder->getName() . '".', $folderurl, 403);
}
$content = $document->getLatestContent();
if (!$content || !SeedDMS_ExtZipExtract_Zip::isZip($content)) {
	zx_error('Das Dokument "' . $document->getName() . '" ist keine ZIP-Datei.', $folderurl, 400);
}
$zippath = rtrim($settings->_contentDir, '/') . '/' . trim($settings->_contentOffsetDir, '/') . '/' . ltrim($content->getPath(), '/');
if (!is_readable($zippath)) {
	zx_error('Die ZIP-Datei ist auf dem Server nicht lesbar.', $folderurl, 500);
}
$zipname = $content->getOriginalFileName() ?: $document->getName() . '.zip';

/* ---------------------------------------------------------------
 * Settings from the Extension Manager
 * ------------------------------------------------------------- */
$extconf = isset($settings->_extensions['zipextract']) && is_array($settings->_extensions['zipextract']) ? $settings->_extensions['zipextract'] : array();
$maxFiles = isset($extconf['maxfiles']) && is_numeric($extconf['maxfiles']) && $extconf['maxfiles'] > 0 ? (int) $extconf['maxfiles'] : 500;
$maxSize = (isset($extconf['maxsize']) && is_numeric($extconf['maxsize']) && $extconf['maxsize'] > 0 ? (float) $extconf['maxsize'] : 500) * 1024 * 1024;
$keepext = !empty($extconf['keepext']);
$flat = !empty($extconf['flat']);
$dupsAllowed = !empty($settings->_enableDuplicateDocNames);

/* ---------------------------------------------------------------
 * Result page
 * ------------------------------------------------------------- */
if (isset($_GET['r'])) {
	$r = zx_unpack($_GET['r'], $settings);
	if ($r === null) {
		zx_error('Ungültiger Link.', $folderurl);
	}
	zx_page_start('ZIP ausgepackt');
	echo '<h1>ZIP ausgepackt</h1>';
	echo '<p class="msg ' . (empty($r['err']) ? 'ok' : 'error') . '">'
		. zx_h($r['docs'] . ' ' . ($r['docs'] == 1 ? 'Dokument' : 'Dokumente') . ' und ' . $r['folders'] . ' ' . ($r['folders'] == 1 ? 'Unterordner' : 'Unterordner') . ' angelegt')
		. ($r['nskip'] ? zx_h(', ' . $r['nskip'] . ' übersprungen') : '') . '.</p>';
	if (!empty($r['err'])) {
		echo '<p class="msg error">' . zx_h($r['err']) . '</p>';
	}
	if (!empty($r['skip'])) {
		echo '<h2>Übersprungen</h2><table><tbody>';
		foreach ($r['skip'] as $s) {
			echo '<tr><td class="name">' . zx_h($s[0]) . '</td><td class="note">' . zx_h($s[1]) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ($r['nskip'] > count($r['skip'])) {
			echo '<p class="hint">… und ' . ($r['nskip'] - count($r['skip'])) . ' weitere (siehe SeedDMS-Log).</p>';
		}
	}
	if (!empty($r['fts'])) {
		echo '<p class="hint">Der Volltextindex wird beim nächsten Indexlauf aktualisiert.</p>';
	}
	if (!empty($r['fid'])) {
		echo '<p class="actions"><a class="btn primary" href="' . zx_h('../../../out/out.ViewFolder.php?folderid=' . (int) $r['fid']) . '">Zum Ordner „' . zx_h($r['fname']) . '“</a> '
			. '<a class="btn" href="' . zx_h($folderurl) . '">Zum Ordner „' . zx_h($folder->getName()) . '“</a></p>';
	} else {
		echo '<p class="actions"><a class="btn primary" href="' . zx_h($folderurl) . '">Zum Ordner „' . zx_h($folder->getName()) . '“</a></p>';
	}
	zx_page_end();
}

/* ---------------------------------------------------------------
 * Read the ZIP and build the plan (preview and unpack)
 * ------------------------------------------------------------- */
$zip = new ZipArchive();
$rc = $zip->open($zippath, defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0);
if ($rc !== true) {
	zx_error('Die Datei "' . $zipname . '" lässt sich nicht als ZIP öffnen (Fehler ' . $rc . ').', $folderurl, 400);
}
$plan = SeedDMS_ExtZipExtract_Zip::plan($zip, $keepext);
// Unpack into a subfolder named after the ZIP document, unless
// "flat" is set in the settings.
if (!$flat) {
	$plan = SeedDMS_ExtZipExtract_Zip::nest($plan, SeedDMS_ExtZipExtract_Zip::targetName($document->getName()));
}
$targetname = isset($plan['target']) ? $plan['target'] : '';

$limitmsg = '';
if (count($plan['files']) > $maxFiles) {
	$limitmsg = 'Die ZIP-Datei enthält ' . count($plan['files']) . ' Dateien, erlaubt sind ' . $maxFiles . '.';
} elseif ($plan['size'] > $maxSize) {
	$limitmsg = 'Ausgepackt wären es ' . zx_size($plan['size']) . ', erlaubt sind ' . zx_size($maxSize) . '.';
}
if ($limitmsg !== '') {
	$limitmsg .= ' Die Grenze lässt sich unter Admin-Tools → Extension Manager → zipextract anpassen.';
}

/**
 * Looks up which target folders already exist (without creating
 * anything). Returns path key => folder object or null.
 */
function zx_existing($folder, $plan) {
	$map = array('' => $folder);
	foreach ($plan['folders'] as $parts) {
		$key = implode("\0", $parts);
		$parentkey = implode("\0", array_slice($parts, 0, -1));
		$parent = isset($map[$parentkey]) ? $map[$parentkey] : null;
		$map[$key] = $parent ? SeedDMS_ExtZipExtract_Zip::findSubFolder($parent, end($parts)) : null;
	}
	return $map;
}

/* ---------------------------------------------------------------
 * POST: unpack
 * ------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$posted = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
	if (!hash_equals(zx_token($user, $documentid, $settings), $posted)) {
		zx_error('Ungültiges oder abgelaufenes Formular. Bitte die Seite neu laden und erneut versuchen.', $folderurl, 403);
	}
	if ($limitmsg !== '') {
		zx_error($limitmsg, $folderurl, 400);
	}
	@set_time_limit(0);
	@ignore_user_abort(true);

	$skipped = $plan['skipped'];
	$ndocs = 0;
	$nfolders = 0;
	$fatal = '';
	$comment = 'Ausgepackt aus "' . $zipname . '"';

	// Create or reuse the folders, parents first.
	$map = array('' => $folder);
	$blocked = array(); // path key => reason, for folders we cannot write to
	foreach ($plan['folders'] as $parts) {
		$key = implode("\0", $parts);
		$parentkey = implode("\0", array_slice($parts, 0, -1));
		if (isset($blocked[$parentkey])) {
			$blocked[$key] = $blocked[$parentkey];
			continue;
		}
		$parent = $map[$parentkey];
		$name = end($parts);
		$sub = SeedDMS_ExtZipExtract_Zip::findSubFolder($parent, $name);
		if ($sub) {
			if ($sub->getAccessMode($user) < M_READWRITE) {
				$blocked[$key] = 'keine Schreibrechte im vorhandenen Ordner "' . implode('/', $parts) . '"';
				continue;
			}
		} else {
			$sub = $parent->addSubFolder($name, $comment, $user, SeedDMS_ExtZipExtract_Zip::nextSequence($parent->getSubFolders()));
			if (!is_object($sub)) {
				$blocked[$key] = 'Ordner "' . implode('/', $parts) . '" konnte nicht angelegt werden';
				zx_log('could not create folder ' . implode('/', $parts) . ' in folder ' . $folder->getID(), true);
				continue;
			}
			$nfolders++;
		}
		$map[$key] = $sub;
	}

	$finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
	$fts = isset($GLOBALS['fulltextservice']) && is_object($GLOBALS['fulltextservice']) && !empty($settings->_enableFullSearch) ? $GLOBALS['fulltextservice'] : null;
	$ftsPending = false;
	$seq = array();
	$written = 0;

	foreach ($plan['files'] as $f) {
		$key = implode("\0", $f['dir']);
		$shown = ($f['zdir'] ? implode('/', $f['zdir']) . '/' : '') . $f['name'];
		if (isset($blocked[$key])) {
			$skipped[] = array('name' => $shown, 'reason' => $blocked[$key]);
			continue;
		}
		$target = $map[$key];
		if (!$dupsAllowed && $target->hasDocumentByName($f['docname'])) {
			$skipped[] = array('name' => $shown, 'reason' => 'Dokument "' . $f['docname'] . '" gibt es dort schon');
			continue;
		}

		// Extract into a temp file; never trust the size from the
		// ZIP directory, cap while copying.
		$tmp = tempnam(sys_get_temp_dir(), 'zx');
		$in = method_exists($zip, 'getStreamIndex') ? $zip->getStreamIndex($f['index']) : $zip->getStream($zip->getNameIndex($f['index']));
		$out = $tmp ? fopen($tmp, 'wb') : false;
		if (!$in || !$out) {
			$skipped[] = array('name' => $shown, 'reason' => 'konnte nicht ausgepackt werden');
			if ($out) fclose($out);
			if ($tmp) @unlink($tmp);
			continue;
		}
		$n = stream_copy_to_stream($in, $out, (int) ($maxSize - $written) + 1);
		fclose($in);
		fclose($out);
		if ($n === false || $written + $n > $maxSize) {
			@unlink($tmp);
			$fatal = 'Abgebrochen: Die ausgepackten Daten überschreiten ' . zx_size($maxSize) . ' (die Größenangaben in der ZIP-Datei stimmen nicht).';
			zx_log($fatal . ' Document ' . $documentid, true);
			break;
		}
		$written += $n;

		$ext = pathinfo($f['name'], PATHINFO_EXTENSION);
		$filetype = $ext !== '' ? '.' . $ext : '';
		$mime = $finfo ? (string) finfo_file($finfo, $tmp) : '';
		if ($mime === '') {
			$mime = 'application/octet-stream';
		}
		if (!isset($seq[$key])) {
			$seq[$key] = SeedDMS_ExtZipExtract_Zip::nextSequence($target->getDocuments());
		}

		// Same core call as op.AddDocument.php ends up in: no
		// reviewers/approvers/workflow, so the document is released.
		$res = $target->addDocument($f['docname'], $comment, 0, $user, '', array(), $tmp, $f['name'], $filetype, $mime, $seq[$key], array(), array(), 1, '', array(), array(), null);
		@unlink($tmp);
		$newdoc = is_array($res) ? $res[0] : $res;
		if (!is_object($newdoc)) {
			$skipped[] = array('name' => $shown, 'reason' => 'Dokument konnte nicht angelegt werden');
			zx_log('could not add document ' . $shown . ' from document ' . $documentid, true);
			continue;
		}
		$seq[$key]++;
		$ndocs++;

		// Best effort: add to the full text index right away, as
		// SeedDMS does on upload. Otherwise the next index run does it.
		if ($fts) {
			try {
				$index = $fts->Indexer();
				if ($index) {
					$index->addDocument($fts->IndexedDocument($newdoc));
					$index->commit();
				} else {
					$ftsPending = true;
				}
			} catch (Throwable $e) {
				$ftsPending = true;
			}
		}
	}
	$zip->close();

	foreach ($skipped as $s) {
		zx_log('document ' . $documentid . ': skipped ' . $s['name'] . ' (' . $s['reason'] . ')');
	}
	zx_log('user ' . $user->getLogin() . ' unpacked document ' . $documentid . ' ("' . $zipname . '") into folder ' . $folder->getID()
		. ': ' . $ndocs . ' documents, ' . $nfolders . ' folders, ' . count($skipped) . ' skipped');

	$r = array(
		'docs' => $ndocs,
		'folders' => $nfolders,
		'nskip' => count($skipped),
		'skip' => array_map(function ($s) { return array($s['name'], $s['reason']); }, array_slice($skipped, 0, 20)),
		'err' => $fatal,
		'fts' => $ftsPending,
		'fid' => ($targetname !== '' && isset($map[$targetname]) && is_object($map[$targetname])) ? $map[$targetname]->getID() : 0,
		'fname' => $targetname,
	);
	header('Location: out.ZipExtract.php?documentid=' . $documentid . '&r=' . zx_pack($r, $settings), true, 303);
	exit;
}

/* ---------------------------------------------------------------
 * GET: preview
 * ------------------------------------------------------------- */
$existing = zx_existing($folder, $plan);
$newfolders = 0;
$subfolders = 0;
foreach ($plan['folders'] as $parts) {
	if ($targetname !== '' && count($parts) === 1) {
		continue; // the target folder itself
	}
	$subfolders++;
	if (!$existing[implode("\0", $parts)]) {
		$newfolders++;
	}
}
$targetexists = $targetname !== '' && $existing[$targetname];
$dups = 0;

zx_page_start('ZIP auspacken');
echo '<p class="back"><a href="' . zx_h($folderurl) . '">← Zurück zum Ordner</a></p>';
echo '<h1>ZIP auspacken</h1>';
echo '<dl class="facts">';
echo '<dt>ZIP-Datei</dt><dd class="name">' . zx_h($zipname) . '</dd>';
if ($targetname !== '') {
	echo '<dt>Ziel</dt><dd>Ordner „' . zx_h($folder->getName()) . ' / ' . zx_h($targetname) . '“ '
		. ($targetexists ? '<span class="note">(existiert schon, wird ergänzt)</span>' : '<span class="note">(wird angelegt)</span>') . '</dd>';
} else {
	echo '<dt>Ziel</dt><dd>Ordner „' . zx_h($folder->getName()) . '“</dd>';
}
echo '<dt>Inhalt</dt><dd>' . count($plan['files']) . ' ' . (count($plan['files']) == 1 ? 'Datei' : 'Dateien') . ', ' . zx_h(zx_size($plan['size']))
	. ($subfolders ? ', ' . $subfolders . ' Unterordner' . ($newfolders < $subfolders ? ' (davon ' . ($subfolders - $newfolders) . ' schon vorhanden)' : '') : '') . '</dd>';
echo '</dl>';

if ($limitmsg !== '') {
	echo '<p class="msg error">' . zx_h($limitmsg) . '</p>';
}

if ($plan['files']) {
	echo '<table><thead><tr><th>Datei</th><th>Dokumentname</th><th class="num">Größe</th><th>Hinweis</th></tr></thead><tbody>';
	$shownrows = 0;
	foreach ($plan['files'] as $f) {
		if (++$shownrows > 300) {
			echo '<tr><td colspan="4" class="hint">… und ' . (count($plan['files']) - 300) . ' weitere</td></tr>';
			break;
		}
		$t = $existing[implode("\0", $f['dir'])];
		$note = '';
		if ($t && $t->hasDocumentByName($f['docname'])) {
			$dups++;
			$note = $dupsAllowed ? 'Name existiert schon (wird zusätzlich angelegt)' : 'existiert schon – wird übersprungen';
		}
		echo '<tr><td class="name">' . zx_h(($f['zdir'] ? implode('/', $f['zdir']) . '/' : '') . $f['name']) . '</td>'
			. '<td>' . zx_h($f['docname']) . '</td>'
			. '<td class="num">' . zx_h(zx_size($f['size'])) . '</td>'
			. '<td class="note">' . zx_h($note) . '</td></tr>';
	}
	echo '</tbody></table>';
} else {
	echo '<p class="msg error">Die ZIP-Datei enthält keine Dateien, die ausgepackt werden können.</p>';
}

if ($plan['skipped']) {
	echo '<h2>Wird übersprungen</h2><table><tbody>';
	foreach ($plan['skipped'] as $s) {
		echo '<tr><td class="name">' . zx_h($s['name']) . '</td><td class="note">' . zx_h($s['reason']) . '</td></tr>';
	}
	echo '</tbody></table>';
}
if ($plan['junk']) {
	echo '<p class="hint">' . $plan['junk'] . ' Systemdateien (__MACOSX, .DS_Store, Thumbs.db, versteckte Dateien) werden ausgelassen.</p>';
}
if ($dups && !$dupsAllowed) {
	echo '<p class="hint">Doppelte Dokumentnamen sind in den SeedDMS-Einstellungen nicht erlaubt; vorhandene Dokumente werden nicht überschrieben.</p>';
}

echo '<form method="post" action="out.ZipExtract.php" class="actions">';
echo '<input type="hidden" name="documentid" value="' . zx_h($documentid) . '">';
echo '<input type="hidden" name="token" value="' . zx_h(zx_token($user, $documentid, $settings)) . '">';
$canrun = $limitmsg === '' && $plan['files'] && (count($plan['files']) > ($dupsAllowed ? 0 : $dups));
echo '<button type="submit" class="btn primary"' . ($canrun ? ' autofocus' : ' disabled') . '>Auspacken</button> ';
echo '<a class="btn" href="' . zx_h($folderurl) . '">Abbrechen</a>';
echo '</form>';
echo '<p class="hint">Die ZIP-Datei selbst bleibt erhalten.</p>';
zx_page_end();
