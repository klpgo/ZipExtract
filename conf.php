<?php
/***************************************************************
* SeedDMS Extension: zipextract
*
* Unpacks a ZIP document into a subfolder (named after the ZIP)
* of the folder it is stored in: every
* file in the ZIP becomes a document, every directory in the ZIP a
* subfolder. Counterpart of folderzip (a ZIP downloaded with
* folderzip unpacks to the same document names again).
*
* Place this whole "zipextract" directory below the "ext"
* directory of your SeedDMS installation, e.g.:
*
*   <seeddms-webroot>/ext/zipextract/conf.php
*   <seeddms-webroot>/ext/zipextract/class.zipextract.php
*   <seeddms-webroot>/ext/zipextract/out/out.ZipExtract.php
*
* Then enable it in Admin Tools -> Extension Manager.
*
* Requires the PHP zip extension (ZipArchive), like folderzip.
***************************************************************/

$EXT_CONF['zipextract'] = array(
	'title' => 'Unpack ZIP into folder',
	'description' => 'Unpacks a ZIP document into a subfolder named after the ZIP. Files become documents, directories become subfolders.',
	'disable' => false,
	'version' => '1.1.0',
	'releasedate' => '2026-12-13',
	'author' => array(
		'name' => 'Klaus Gottschalk',
		'email' => 'klaus.gottschalk@kgem.de',
		'company' => '',
	),
	'config' => array(
		'maxfiles' => array(
			'title' => 'Max. Anzahl Dateien pro ZIP',
			'type' => 'input',
			'size' => 6,
		),
		'maxsize' => array(
			'title' => 'Max. Gesamtgröße ausgepackt in MB',
			'type' => 'input',
			'size' => 6,
		),
		'flat' => array(
			'title' => 'Ohne eigenen Unterordner direkt in den Ordner des ZIP auspacken',
			'type' => 'checkbox',
		),
		'keepext' => array(
			'title' => 'Dateiendung im Dokumentnamen behalten',
			'type' => 'checkbox',
		),
	),
	'constraints' => array(
		'depends' => array('php' => '7.2.0-', 'seeddms' => '6.0.0-'),
	),
	'icon' => 'icon.png',
	'changelog' => 'changelog.md',
	'changes' => array(
		'1.1.0' => array(
			'Unpacks into a subfolder named after the ZIP document (an existing one is reused)',
			'A ZIP whose only top-level directory already has that name is not nested twice',
			'Setting to unpack directly into the folder of the ZIP as before',
			'Result page links to the new folder',
		),
		'1.0.0' => array(
			'Initial version',
			'Unpack icon in the action column of ZIP documents',
			'Preview page listing files, subfolders and skipped entries before unpacking',
			'Files become documents, directories become subfolders of the folder the ZIP is stored in',
			'Configurable limits for number of files and unpacked size',
		),
	),
	'class' => array(
		'file' => 'class.zipextract.php',
		'name' => 'SeedDMS_ExtZipExtract',
	),
);
