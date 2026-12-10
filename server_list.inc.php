<?php
/**
 * @File name : server_list.inc.php
 * Daftar Server SLiMS Target untuk Plugin SLiMS Copy.
 * Gunakan URL dasar OPAC (http:// atau https://) tanpa akhiran /index.php.
 */

defined('INDEX_AUTH') OR die('Direct access not allowed!');

// Reset array agar bersih dari daftar bawaan
$sysconf['marc_XML_source'] = [];

// Daftar server SLiMS aktif (teruji mendukung resultXML & show_detail XML)
$sysconf['marc_XML_source'][] = ['uri' => 'https://pustaka.kemendikdasmen.go.id/libdikbud/', 'desc' => 'Perpustakaan Pusat Kemendikdasmen RI'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://pustaka-digital.kemendikdasmen.go.id/', 'desc' => 'Pustaka Digital Kemendikdasmen'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://perpustakaan.kemendagri.go.id/opac/', 'desc' => 'Perpustakaan Kemendagri'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://opac.ushuluddin.uinjkt.ac.id/', 'desc' => 'OPAC Ushuluddin UIN Jakarta'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://library.isi-padangpanjang.ac.id/', 'desc' => 'ISI Padang Panjang'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://library.unjani.id/', 'desc' => 'Perpustakaan UNJANI'];
$sysconf['marc_XML_source'][] = ['uri' => 'https://perpus.man2kotamalang.sch.id/', 'desc' => 'Perpustakaan MAN 2 Kota Malang'];
