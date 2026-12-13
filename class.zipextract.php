<?php
/***************************************************************
* Extension: zipextract
* Adds an "unpack" icon to the action column of ZIP documents in
* the folder view, and holds the ZIP logic shared with
* out/out.ZipExtract.php.
***************************************************************/

/**
 * init() runs on every request once the extension is enabled.
 * Registers a hook for SeedDMS's ViewFolder view.
 */
class SeedDMS_ExtZipExtract extends SeedDMS_ExtBase {
	function init() { /* {{{ */
		$GLOBALS['SEEDDMS_HOOKS']['view']['viewFolder'][] = new SeedDMS_ExtZipExtract_ViewFolderHook();
	} /* }}} */
}

/**
 * Hook object for the ViewFolder view.
 */
class SeedDMS_ExtZipExtract_ViewFolderHook {

	/**
	 * Adds the unpack icon to the action column of a document row
	 * (next to delete/edit/lock), only for ZIP documents in folders
	 * the user may write to. Uses the array form of an action, so it
	 * also works with "action menu as dropdown" enabled.
	 */
	function documentRowAction($view, $document, $actions) { /* {{{ */
		$user = $view->getParam('user');
		$settings = $view->getParam('settings');
		if (!is_object($user) || $user->isGuest() || !is_array($actions)) {
			return $actions;
		}
		$content = $document->getLatestContent();
		if (!$content || !SeedDMS_ExtZipExtract_Zip::isZip($content)) {
			return $actions;
		}
		$folder = $document->getFolder();
		if (!is_object($folder) || $folder->getAccessMode($user) < M_READWRITE || $document->getAccessMode($user) < M_READ) {
			return $actions;
		}
		$root = is_object($settings) ? $settings->_httpRoot : '../';
		$actions['zipextract'] = array(
			'link' => $root . 'ext/zipextract/out/out.ZipExtract.php?documentid=' . $document->getID(),
			'title' => 'ZIP in diesen Ordner auspacken',
			'label' => 'ZIP auspacken',
			'icon' => 'file-archive-o',
		);
		return $actions;
	} /* }}} */
}

/**
 * Reading a ZIP and turning it into a plan of folders and files.
 */
class SeedDMS_ExtZipExtract_Zip {

	/** Files that are never imported (OS metadata). */
	static $junk = array('.ds_store', 'thumbs.db', 'desktop.ini');

	/**
	 * Whether a document content (version) is a ZIP archive. Office
	 * files (docx, xlsx, ...) are ZIPs internally, so the file
	 * extension decides; the MIME type only if there is none.
	 */
	static function isZip($content) { /* {{{ */
		$ext = strtolower(ltrim((string) $content->getFileType(), '.'));
		if ($ext !== '') {
			return $ext === 'zip';
		}
		return in_array(strtolower((string) $content->getMimeType()), array('application/zip', 'application/x-zip-compressed', 'application/x-zip'), true);
	} /* }}} */

	/**
	 * Name of entry $i as UTF-8. libzip already converts names
	 * without the UTF-8 flag from CP437 (old Windows ZIPs); this is
	 * only a fallback in case a name still is not valid UTF-8.
	 */
	static function entryName(ZipArchive $zip, $i) { /* {{{ */
		$name = $zip->getNameIndex($i);
		if ($name === false) {
			return false;
		}
		if (function_exists('mb_check_encoding') && !mb_check_encoding($name, 'UTF-8')) {
			$conv = function_exists('iconv') ? @iconv('CP850', 'UTF-8//TRANSLIT', $name) : false;
			$name = $conv !== false ? $conv : zipextract_latin1_to_utf8($name);
		}
		return $name;
	} /* }}} */

	/**
	 * Cleans one path component: no control characters, no leading
	 * or trailing blanks.
	 */
	static function cleanPart($p) { /* {{{ */
		return trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $p));
	} /* }}} */

	/**
	 * Document name for a file name: without extension, unless
	 * $keepext (same rule as folderzip uses the other way round:
	 * document name + extension = file name in the ZIP).
	 */
	static function docName($filename, $keepext) { /* {{{ */
		if ($keepext) {
			return $filename;
		}
		$dot = strrpos($filename, '.');
		return ($dot !== false && $dot > 0) ? substr($filename, 0, $dot) : $filename;
	} /* }}} */

	/**
	 * Reads the ZIP's table of contents and returns the plan:
	 *   'files'   => list of array('index', 'dir' (array of parts),
	 *                'name', 'docname', 'size')
	 *   'folders' => list of directory paths (arrays of parts), parents
	 *                before children
	 *   'skipped' => list of array('name', 'reason')
	 *   'junk'    => number of OS metadata entries left out silently
	 *   'size'    => total unpacked size of 'files'
	 * Nothing is extracted here.
	 */
	static function plan(ZipArchive $zip, $keepext) { /* {{{ */
		$files = array();
		$folders = array();
		$skipped = array();
		$junk = 0;
		$size = 0;

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$raw = self::entryName($zip, $i);
			$stat = $zip->statIndex($i);
			if ($raw === false || $stat === false) {
				$skipped[] = array('name' => '#' . $i, 'reason' => 'Eintrag nicht lesbar');
				continue;
			}
			$name = str_replace('\\', '/', $raw);
			$isdir = substr($name, -1) === '/';
			$parts = array();
			$bad = false;
			foreach (explode('/', $name) as $p) {
				$p = self::cleanPart($p);
				if ($p === '' || $p === '.') {
					continue;
				}
				if ($p === '..') {
					$bad = true;
					break;
				}
				$parts[] = $p;
			}
			if ($bad) {
				$skipped[] = array('name' => $name, 'reason' => 'Pfad mit ".." – aus Sicherheitsgründen übersprungen');
				continue;
			}
			if (!$parts) {
				continue;
			}
			// OS metadata: macOS resource forks, Finder/Explorer files,
			// hidden files and directories.
			$isjunk = $parts[0] === '__MACOSX';
			foreach ($parts as $p) {
				if ($p[0] === '.' || in_array(strtolower($p), self::$junk, true)) {
					$isjunk = true;
				}
			}
			if ($isjunk) {
				$junk++;
				continue;
			}

			$dirparts = $isdir ? $parts : array_slice($parts, 0, -1);
			for ($d = 1; $d <= count($dirparts); $d++) {
				$folders[implode("\0", array_slice($dirparts, 0, $d))] = array_slice($dirparts, 0, $d);
			}
			if ($isdir) {
				continue;
			}
			if (!empty($stat['encryption_method'])) {
				$skipped[] = array('name' => implode('/', $parts), 'reason' => 'verschlüsselt');
				continue;
			}
			$filename = end($parts);
			$files[] = array(
				'index' => $i,
				'dir' => $dirparts,
				'zdir' => $dirparts,
				'name' => $filename,
				'docname' => self::docName($filename, $keepext),
				'size' => (int) $stat['size'],
			);
			$size += (int) $stat['size'];
		}

		// Parents before children.
		uasort($folders, function ($a, $b) {
			return count($a) - count($b) ?: strnatcasecmp(implode('/', $a), implode('/', $b));
		});
		usort($files, function ($a, $b) {
			return strnatcasecmp(implode('/', $a['dir']) . '/' . $a['name'], implode('/', $b['dir']) . '/' . $b['name']);
		});

		return array(
			'files' => $files,
			'folders' => array_values($folders),
			'skipped' => $skipped,
			'junk' => $junk,
			'size' => $size,
		);
	} /* }}} */

	/**
	 * Name of the folder a ZIP document is unpacked into: the
	 * document name, without a trailing ".zip".
	 */
	static function targetName($docname) { /* {{{ */
		$n = trim(preg_replace('/\.zip$/i', '', trim((string) $docname)));
		$n = self::cleanPart(str_replace(array('/', '\\'), '_', $n));
		return $n !== '' ? $n : 'ZIP';
	} /* }}} */

	/**
	 * Puts everything of the plan below the folder $name. If the ZIP
	 * already holds exactly one top-level directory of that name
	 * (e.g. a recursive download from folderzip), it is used as is,
	 * so there is no "name/name/..." nesting. 'zdir' keeps the path
	 * inside the ZIP for display.
	 */
	static function nest($plan, $name) { /* {{{ */
		$wrapped = count($plan['files']) > 0;
		foreach ($plan['files'] as $f) {
			if (!$f['dir'] || $f['dir'][0] !== $name) {
				$wrapped = false;
				break;
			}
		}
		foreach ($plan['folders'] as $parts) {
			if ($parts[0] !== $name) {
				$wrapped = false;
				break;
			}
		}
		if (!$wrapped) {
			foreach ($plan['files'] as &$f) {
				$f['dir'] = array_merge(array($name), $f['dir']);
			}
			unset($f);
			$folders = array(array($name));
			foreach ($plan['folders'] as $parts) {
				$folders[] = array_merge(array($name), $parts);
			}
			$plan['folders'] = $folders;
		}
		$plan['target'] = $name;
		$plan['wrapped'] = $wrapped;
		return $plan;
	} /* }}} */

	/** Subfolder of $parent with exactly this name, or null. */
	static function findSubFolder($parent, $name) { /* {{{ */
		$subs = $parent->getSubFolders();
		if (is_array($subs)) {
			foreach ($subs as $sub) {
				if ($sub->getName() === $name) {
					return $sub;
				}
			}
		}
		return null;
	} /* }}} */

	/** Next free sequence number at the end of a list of objects. */
	static function nextSequence($objects) { /* {{{ */
		$max = 0;
		if (is_array($objects)) {
			foreach ($objects as $o) {
				$max = max($max, (float) $o->getSequence());
			}
		}
		return $max + 1;
	} /* }}} */
}

/** Last-resort conversion (Latin-1) without the deprecated utf8_encode(). */
if (!function_exists('zipextract_latin1_to_utf8')) { function zipextract_latin1_to_utf8($s) {
	return function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1') : preg_replace('/[\x80-\xff]/', '_', $s);
}
}
