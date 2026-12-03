<?php
/**
 * @package health
 */

global $gBitInstaller;

$X = BIT_DB_PREFIX;

$gBitInstaller->registerPackageUpgrade(
	[
		'package'     => HEALTH_PKG_NAME,
		'version'     => '5.0.6',
		'description' => 'Register the NOTE xref item and its own \'notes\' group: a single-day note typed in '
			.'by hand (a changed tablet, an illness) with a free-format category (xkey_ext) and '
			.'the note text (data). The first editable item in this package - every imported item is multiple=-1 '
			.'(read-only) - so view_day.php offers add/edit on this group only, and the calendar day tile and '
			.'the Summary tab show the notes. See admin/schema_inc.php for the same INSERTs (fresh installs).',
	],
	[
		[ 'QUERY' => [
			'SQL92' => [
				"INSERT INTO `{$X}liberty_xref_group` (`x_group`,`content_type_guid`,`title`,`sort_order`,`role_id`,`type_href`,`template`) VALUES ('notes','healthday','Notes',10,3,'','')",
				"INSERT INTO `{$X}liberty_xref_item` (`item`,`content_type_guid`,`x_group`,`cross_ref_title`,`multiple`,`sort_order`,`role_id`,`cross_ref_href`,`template`,`data`) VALUES ('NOTE','healthday','notes','Note',1,15,3,'','note',NULL)",
			],
		]],
	]
);
