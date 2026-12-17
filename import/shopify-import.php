<?php
/**
 * Importiert den bereinigten Shopify-Export (scripts/import/shopify-produkte.csv) in WooCommerce.
 *
 * - einfache und variable Produkte mit allen Varianten, Preisen, Streichpreisen, Beständen
 * - Kategorien nach Produkttyp, Schlagwörter, SEO-Titel und -Beschreibung (für Rank Math)
 * - Pflege-, Sicherheits- und Größenhinweise als eigene Felder (Reiter auf der Produktseite)
 * - Fotos direkt vom Shopify-CDN
 *
 * Läuft mehrfach ohne Doppelungen (Abgleich über den Shopify-Handle).
 * Nur für Test- und Entwicklungsumgebungen.
 *
 * Aufruf: npm run wp -- eval-file wp-content/ibr-scripts/shopify-import.php
 * Optional: IBR_IMPORT_MAX_IMAGES (Fotos pro Produkt, Standard alle),
 *           IBR_IMPORT_CSV (Pfad zur CSV),
 *           IBR_IMPORT_IMAGE_DIR (Ordner mit vorab geladenen Fotos <md5(URL)>.jpg – Browser-Testshop),
 *           IBR_IMPORT_REMOTE_IMAGES (true: nur Verweis aufs Shopify-CDN, Foto lädt der Browser)
 *
 * @package ibr-scripts
 */

defined( 'ABSPATH' ) || exit;

function ibr_import_log( string $msg ): void {
	class_exists( 'WP_CLI' ) ? WP_CLI::log( $msg ) : print( $msg . "\n" );
}

if ( 'production' === wp_get_environment_type() ) {
	throw new RuntimeException( 'Der Test-Import läuft nicht auf der Live-Seite.' );
}
if ( ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'WooCommerce ist nicht aktiv.' );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$ibr_csv        = defined( 'IBR_IMPORT_CSV' ) ? IBR_IMPORT_CSV : __DIR__ . '/import/shopify-produkte.csv';
$ibr_max_images = defined( 'IBR_IMPORT_MAX_IMAGES' ) ? (int) IBR_IMPORT_MAX_IMAGES : 99;

// Keine Zwischengrößen erzeugen: spart beim Testimport viel Zeit, WooCommerce nimmt dann das Original.
add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
add_filter( 'big_image_size_threshold', '__return_false' );

// Shop-Grundeinstellungen.
update_option( 'blogname', 'Inspired by Rocket' );
update_option( 'blogdescription', 'Besondere Lieblingsstücke für Hund & Mensch' );
update_option( 'woocommerce_currency', 'EUR' );
update_option( 'woocommerce_default_country', 'DE' );
update_option( 'woocommerce_price_decimal_sep', ',' );
update_option( 'woocommerce_price_thousand_sep', '.' );
update_option( 'woocommerce_currency_pos', 'right_space' );
update_option( 'woocommerce_manage_stock', 'yes' );
update_option( 'woocommerce_weight_unit', 'kg' );
update_option( 'woocommerce_coming_soon', 'no' );

/* ---------- Deutsche Texte und Seiten ----------
 * WooCommerce und Germanized legen Seiten und Texte beim Aktivieren an – oft bevor die
 * deutsche Sprache aktiv ist. Hier werden sie auf Deutsch gebracht.
 */

switch_to_locale( 'de_DE' );

/**
 * Germanized-Einstellung übersetzen, auch verschachtelt (z. B. Texte der Checkboxen in der Kasse).
 */
function ibr_import_translate_gzd( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'ibr_import_translate_gzd', $value );
	}
	if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 600 ) {
		return $value;
	}
	// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain
	return translate( $value, 'woocommerce-germanized' );
}

// Germanized-Texte: gespeicherte englische Standardtexte über die Plugin-Übersetzung ersetzen.
$ibr_gzd_fixed = 0;
global $wpdb;
foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_gzd\\_%'" ) as $ibr_opt ) {
	$ibr_val = get_option( $ibr_opt );
	$ibr_de  = ibr_import_translate_gzd( $ibr_val );
	if ( $ibr_de !== $ibr_val ) {
		update_option( $ibr_opt, $ibr_de );
		++$ibr_gzd_fixed;
	}
}

// Diese Texte sicher auf Deutsch setzen, falls keine Übersetzung geladen war.
$ibr_gzd_texts = array(
	'woocommerce_gzd_order_submit_btn_text' => 'Zahlungspflichtig bestellen',
	'woocommerce_gzd_checkout_legal_text'   => 'Mit deiner Bestellung erklärst du dich mit unseren {term_link}AGB{/term_link} einverstanden und hast die {revocation_link}Widerrufsbelehrung{/revocation_link} zur Kenntnis genommen.',
	'woocommerce_gzd_shipping_costs_text'   => 'zzgl. {link}Versandkosten{/link}',
	'woocommerce_gzd_free_shipping_text'    => 'versandkostenfrei',
);
// Bestellknopf immer eindeutig benennen (Button-Lösung, § 312j BGB).
update_option( 'woocommerce_gzd_order_submit_btn_text', 'Zahlungspflichtig bestellen' );
foreach ( $ibr_gzd_texts as $ibr_opt => $ibr_text ) {
	$ibr_val = get_option( $ibr_opt, null );
	if ( null === $ibr_val || preg_match( '/\b(the|our|your|Buy|Shipping|plus|With)\b/', (string) $ibr_val ) ) {
		update_option( $ibr_opt, $ibr_text );
		++$ibr_gzd_fixed;
	}
}

// Was noch englisch aussieht, im Protokoll zeigen.
foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_gzd\\_%'" ) as $ibr_opt ) {
	$ibr_val = get_option( $ibr_opt );
	$ibr_flat = is_array( $ibr_val ) ? wp_json_encode( $ibr_val, JSON_UNESCAPED_UNICODE ) : (string) $ibr_val;
	if ( preg_match( '/\b(the|your|our|Shipping Costs|Buy now|With your order)\b/i', $ibr_flat ) ) {
		ibr_import_log( "Hinweis: noch englisch: $ibr_opt = " . substr( $ibr_flat, 0, 160 ) );
	}
}
ibr_import_log( "Germanized-Texte auf Deutsch: $ibr_gzd_fixed" );

// Seiten deutsch benennen (Adresse inklusive).
$ibr_pages = array(
	'woocommerce_cart_page_id'      => array( 'Warenkorb', 'warenkorb' ),
	'woocommerce_checkout_page_id'  => array( 'Kasse', 'kasse' ),
	'woocommerce_myaccount_page_id' => array( 'Mein Konto', 'mein-konto' ),
	'woocommerce_shop_page_id'      => array( 'Shop', 'shop' ),
	'woocommerce_terms_page_id'     => array( 'AGB', 'agb' ),
	'woocommerce_revocation_page_id' => array( 'Widerrufsbelehrung', 'widerruf' ),
	'woocommerce_imprint_page_id'   => array( 'Impressum', 'impressum' ),
	'woocommerce_data_security_page_id' => array( 'Datenschutz', 'datenschutz' ),
	'woocommerce_payment_methods_page_id' => array( 'Zahlungsarten', 'zahlungsarten' ),
	'woocommerce_shipping_costs_page_id'  => array( 'Versand & Zahlung', 'versand' ),
);
foreach ( $ibr_pages as $ibr_opt => list( $ibr_title, $ibr_slug ) ) {
	$ibr_pid = (int) get_option( $ibr_opt );
	if ( $ibr_pid && get_post( $ibr_pid ) && get_the_title( $ibr_pid ) !== $ibr_title ) {
		wp_update_post( array( 'ID' => $ibr_pid, 'post_title' => $ibr_title, 'post_name' => $ibr_slug ) );
	}
}

// Seiten aus Vorlagen des Themes: FAQ (Text: docs/inhalte/faq.md) und Kontakt.
update_option( 'ibr_contact_email', 'info@inspiredbyrocket.de' );
foreach ( array( 'faq' => array( 'Häufige Fragen', 'ibr-theme/faq' ), 'kontakt' => array( 'Kontakt', 'ibr-theme/kontakt' ) ) as $ibr_slug => list( $ibr_title, $ibr_pattern_name ) ) {
	$ibr_pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $ibr_pattern_name );
	if ( ! $ibr_pattern ) {
		continue;
	}
	$ibr_page      = get_page_by_path( $ibr_slug );
	$ibr_page_post = array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => $ibr_title,
		'post_name'    => $ibr_slug,
		'post_content' => $ibr_pattern['content'],
	);
	if ( $ibr_page ) {
		$ibr_page_post['ID'] = $ibr_page->ID;
	}
	wp_insert_post( wp_slash( $ibr_page_post ) );
	ibr_import_log( "Seite „{$ibr_title}“ angelegt bzw. aktualisiert." );
}

// Test-Zahlungsart, damit die Kasse durchgespielt werden kann (keine echten Zahlungen).
update_option(
	'woocommerce_bacs_settings',
	array_merge(
		(array) get_option( 'woocommerce_bacs_settings', array() ),
		array(
			'enabled'      => 'yes',
			'title'        => 'Überweisung (Vorkasse)',
			'description'  => 'Testshop: Es wird nichts abgebucht. Die Bankdaten folgen in der Bestellbestätigung.',
			'instructions' => 'Bitte überweise den Betrag innerhalb von 7 Tagen.',
		)
	)
);

restore_previous_locale();

// Versand: nur innerhalb Deutschlands, DHL nach Gewicht (Preise sind Platzhalter).
update_option( 'woocommerce_allowed_countries', 'specific' );
update_option( 'woocommerce_specific_allowed_countries', array( 'DE' ) );
update_option( 'woocommerce_ship_to_countries', '' );
update_option( 'woocommerce_ship_to_destination', 'billing' );
update_option( 'woocommerce_enable_shipping_calc', 'yes' );
// Versandklasse „Nur Paket“ für Artikel, die nicht ins Kleinpaket passen (Größe, Glas).
$ibr_class = get_term_by( 'slug', 'nur-paket', 'product_shipping_class' );
$ibr_class_id = $ibr_class ? (int) $ibr_class->term_id : (int) ( wp_insert_term( 'Nur Paket', 'product_shipping_class', array( 'slug' => 'nur-paket', 'description' => 'Passt nicht ins DHL Kleinpaket (über 35 × 25 × 8 cm oder zerbrechlich).' ) )['term_id'] ?? 0 );

$ibr_zone_id = 0;
foreach ( WC_Shipping_Zones::get_zones() as $ibr_z ) {
	if ( 'Deutschland' === $ibr_z['zone_name'] ) {
		$ibr_zone_id = (int) $ibr_z['id'];
	}
}
if ( ! $ibr_zone_id ) {
	$ibr_zone = new WC_Shipping_Zone();
	$ibr_zone->set_zone_name( 'Deutschland' );
	$ibr_zone->add_location( 'DE', 'country' );
	$ibr_zone->save();
	// Zuerst das günstigere Kleinpaket (bis 1 kg), dann das Paket.
	$ibr_methods = array(
		array( 'title' => 'DHL Kleinpaket', 'tiers' => '1: 4,19', 'exclude' => 'nur-paket' ),
		// Preise wie im bisherigen Shop (Stand Dezember 2026).
		array( 'title' => 'DHL Paket', 'tiers' => "2: 6,79\n5: 8,35\n10: 10,49\n20: 18,99", 'exclude' => '' ),
	);
	foreach ( $ibr_methods as $ibr_m ) {
		$ibr_instance = $ibr_zone->add_shipping_method( 'ibr_gewicht' );
		update_option(
			'woocommerce_ibr_gewicht_' . $ibr_instance . '_settings',
			array( 'title' => $ibr_m['title'], 'tiers' => $ibr_m['tiers'], 'exclude' => $ibr_m['exclude'], 'free_from' => '' )
		);
	}
	ibr_import_log( 'Versandzone Deutschland: DHL Kleinpaket (bis 1 kg) und DHL Paket angelegt (Platzhalter-Preise).' );
}

/* ---------- Kategorien ---------- */

/**
 * Kategorie (optional unter einer Elternkategorie) mit festem Slug anlegen.
 */
function ibr_import_category( string $name, string $slug, int $parent = 0 ): int {
	$term = get_term_by( 'slug', $slug, 'product_cat' );
	if ( $term ) {
		return (int) $term->term_id;
	}
	$term = wp_insert_term( $name, 'product_cat', array( 'slug' => $slug, 'parent' => $parent ) );
	return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
}

$ibr_cat_hund   = ibr_import_category( 'Für deinen Hund', 'hund' );
$ibr_cat_mensch = ibr_import_category( 'Für dich', 'mensch' );
$ibr_cats       = array(
	'leinen'      => ibr_import_category( 'Leinen', 'leinen', $ibr_cat_hund ),
	'halsbaender' => ibr_import_category( 'Halsbänder', 'halsbaender', $ibr_cat_hund ),
	'marken'      => ibr_import_category( 'Hundemarken', 'hundemarken', $ibr_cat_hund ),
	'decken'      => ibr_import_category( 'Decken', 'decken', $ibr_cat_hund ),
	'leckerli'    => ibr_import_category( 'Leckerli-Gläser', 'leckerli-glaeser', $ibr_cat_hund ),
	'handyketten' => ibr_import_category( 'Handyketten', 'handyketten', $ibr_cat_mensch ),
	'schmuck'     => ibr_import_category( 'Schmuck', 'schmuck', $ibr_cat_mensch ),
	'tassen'      => ibr_import_category( 'Tassen', 'tassen', $ibr_cat_mensch ),
	'taschen'     => ibr_import_category( 'Taschen', 'taschen', $ibr_cat_mensch ),
	'karten'      => ibr_import_category( 'Postkarten & Poster', 'postkarten-poster', $ibr_cat_mensch ),
	'gutscheine'  => ibr_import_category( 'Gutscheine', 'gutscheine' ),
	'workshops'   => ibr_import_category( 'Workshops', 'workshops' ),
);

/**
 * Kategorie aus Shopify-Produkttyp und Titel ableiten.
 */
function ibr_import_category_for( string $type, string $title, array $cats ): int {
	if ( false !== stripos( $title, 'Workshop' ) ) {
		return $cats['workshops'];
	}
	if ( false !== stripos( $title, 'Tote Bag' ) ) {
		return $cats['taschen'];
	}
	$map = array(
		'Hundeleinen'       => 'leinen',
		'Hundehalsband'     => 'halsbaender',
		'Hundemarke'        => 'marken',
		'Hundedecken'       => 'decken',
		'Aufbewahrung'      => 'leckerli',
		'Handykette'        => 'handyketten',
		'Halskette'         => 'schmuck',
		'Tasse'             => 'tassen',
		'Postkarte'         => 'karten',
		'Poster'            => 'karten',
		'Geschenkgutschein' => 'gutscheine',
	);
	return $cats[ $map[ $type ] ?? 'gutscheine' ] ?? 0;
}

// Diese Stücke erscheinen zuerst (Startseite „Eure Favoriten“).
$ibr_favorites = array( 'hundeleine-maya', 'hundehalsband-friendship', 'hundeleine-lotte', 'handykette-leo' );

/* ---------- Hilfsfunktionen ---------- */

/**
 * Optionsnamen aus Shopify säubern: „Beschläge:“ → „Beschläge“.
 */
function ibr_import_option_name( string $name ): string {
	$name = preg_replace( '/:\s*(?=\()/u', ' ', trim( $name ) ); // „Halsumfang: (in cm)“ → „Halsumfang (in cm)“
	return trim( preg_replace( '/:\s*$/u', '', $name ) );        // „Beschläge:“ → „Beschläge“
}

/**
 * Foto vom Shopify-CDN in die Mediathek holen (einmal pro URL).
 */
function ibr_import_image( string $url, string $alt, int $parent ): int {
	if ( '' === $url ) {
		return 0;
	}
	$key      = md5( strtok( $url, '?' ) );
	$existing = get_posts(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'meta_key'    => '_ibr_source',
			'meta_value'  => $key,
			'numberposts' => 1,
			'fields'      => 'ids',
		)
	);
	if ( $existing ) {
		return (int) $existing[0];
	}

	// Shopify liefert auf Wunsch kleinere Fassungen; 900 px reichen für den Shop.
	$sized = add_query_arg( 'width', 900, $url );

	// Browser-Testshop: nur einen Verweis anlegen, das Foto lädt der Browser direkt von Shopify.
	if ( defined( 'IBR_IMPORT_REMOTE_IMAGES' ) && IBR_IMPORT_REMOTE_IMAGES ) {
		$id = wp_insert_attachment(
			array(
				'post_title'     => $alt,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'guid'           => $sized,
			),
			false,
			$parent
		);
		update_post_meta( $id, '_ibr_remote_url', $sized );
		update_post_meta( $id, '_ibr_source', $key );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		// Die meisten Shop-Fotos sind Hochformat 9:16; genaue Maße sind ohne Download nicht bekannt.
		wp_update_attachment_metadata( $id, array( 'width' => 900, 'height' => 1600, 'file' => '', 'sizes' => array() ) );
		return (int) $id;
	}

	// Browser-Testshop: Das Foto hat Playground vorab abgeholt und hier abgelegt (gleiche Herkunft, jeder Browser zeigt es).
	if ( defined( 'IBR_IMPORT_IMAGE_DIR' ) ) {
		$local = IBR_IMPORT_IMAGE_DIR . '/' . $key . '.jpg';
		if ( ! file_exists( $local ) ) {
			ibr_import_log( '  Foto nicht vorab geladen: ' . basename( strtok( $url, '?' ) ) );
			return 0;
		}
		$tmp = wp_tempnam( $key . '.jpg' );
		copy( $local, $tmp );
	} else {
		$tmp = download_url( $sized, 30 );
	}
	if ( is_wp_error( $tmp ) ) {
		ibr_import_log( '  Foto nicht geladen: ' . $tmp->get_error_message() );
		return 0;
	}
	$name = sanitize_file_name( basename( strtok( $url, '?' ) ) );
	if ( ! preg_match( '/\.(jpe?g|png|webp|gif)$/i', $name ) ) {
		$name .= '.jpg';
	}
	$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $parent );
	if ( is_wp_error( $id ) ) {
		@unlink( $tmp );
		ibr_import_log( '  Foto nicht übernommen: ' . $id->get_error_message() );
		return 0;
	}
	update_post_meta( $id, '_ibr_source', $key );
	if ( '' !== $alt ) {
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	}
	return (int) $id;
}

/**
 * SKU nur setzen, wenn sie noch frei ist.
 */
function ibr_import_sku( WC_Product $product, string $sku ): void {
	if ( '' === $sku ) {
		return;
	}
	$owner = wc_get_product_id_by_sku( $sku );
	if ( $owner && $owner !== $product->get_id() ) {
		ibr_import_log( "  Artikelnummer doppelt, übersprungen: $sku" );
		return;
	}
	try {
		$product->set_sku( $sku );
	} catch ( WC_Data_Exception $e ) {
		ibr_import_log( "  Artikelnummer nicht gesetzt ($sku): " . $e->getMessage() );
	}
}

/**
 * Preise, Bestand, Gewicht aus einer Shopify-Variantenzeile übernehmen.
 */
function ibr_import_variant_data( WC_Product $product, array $row ): void {
	$price   = (float) $row['Variant Price'];
	$compare = (float) $row['Variant Compare At Price'];
	if ( $compare > $price ) {
		$product->set_regular_price( wc_format_decimal( $compare ) );
		$product->set_sale_price( wc_format_decimal( $price ) );
	} else {
		$product->set_regular_price( wc_format_decimal( $price ) );
		$product->set_sale_price( '' );
	}
	$product->set_manage_stock( true );
	$product->set_stock_quantity( (int) $row['Variant Inventory Qty'] );
	$product->set_backorders( 'continue' === $row['Variant Inventory Policy'] ? 'notify' : 'no' );
	if ( (float) $row['Variant Grams'] > 0 ) {
		$product->set_weight( wc_format_decimal( (float) $row['Variant Grams'] / 1000, 3 ) );
	}
	if ( 'false' === $row['Variant Requires Shipping'] ) {
		$product->set_virtual( true );
	}
}

/* ---------- CSV lesen ---------- */

if ( ! file_exists( $ibr_csv ) ) {
	throw new RuntimeException( "CSV nicht gefunden: $ibr_csv" );
}
$ibr_fh     = fopen( $ibr_csv, 'r' );
$ibr_header = fgetcsv( $ibr_fh, 0, ',', '"', '' );
$ibr_groups = array();
while ( ( $ibr_line = fgetcsv( $ibr_fh, 0, ',', '"', '' ) ) !== false ) {
	$ibr_row                          = array_combine( $ibr_header, array_pad( $ibr_line, count( $ibr_header ), '' ) );
	$ibr_groups[ $ibr_row['Handle'] ][] = $ibr_row;
}
fclose( $ibr_fh );

/*
 * Modelle, die in Shopify als getrennte Produkte je Seilstärke angelegt sind, zu einem Produkt
 * mit der Auswahl „Stärke“ zusammenführen. Preise, Bestände und Fotos bleiben je Stärke erhalten.
 */
// 8 mm steht immer zuerst: Die Auswahl startet mit dem günstigeren Preis.
$ibr_merges = array(
	'hundeleine-lotte'     => array(
		'title' => 'Hundeleine LOTTE',
		'attr'  => 'Stärke',
		'parts' => array( 'hundeleine-lotte-8-mm' => '8 mm', 'hundeleine-lotte' => '10 mm' ),
	),
	'hundeleine-bella'     => array(
		'title' => 'Hundeleine BELLA',
		'attr'  => 'Stärke',
		'parts' => array( 'hundeleine-bella-8-mm' => '8 mm', 'hundeleine-bella' => '10 mm' ),
	),
	'hundeleine-retriever' => array(
		'title' => 'Hundeleine RETRIEVER',
		'attr'  => 'Stärke',
		'parts' => array( 'hundeleine-retriever-8-mm' => '8 mm', 'hundeleine-retriever-10-mm' => '10 mm' ),
	),
	'erweiterung-bella'    => array(
		'title' => 'Erweiterung für BELLA',
		'attr'  => 'Stärke',
		'parts' => array( 'hundeleine-bella-8-mm-kopie' => '8 mm', 'erweiterung-fur-bella-8-mm-kopie' => '10 mm' ),
	),
	'hundeleine-schleppi'  => array(
		'title' => 'Hundeleine SCHLEPPI',
		'attr'  => 'Stärke',
		'parts' => array( 'hundeleine-schleppi-8-mm' => '8 mm', 'hundeleine-schleppi-10-mm' => '10 mm' ),
	),
);
foreach ( $ibr_merges as $ibr_target => $ibr_merge ) {
	$ibr_merged   = array();
	$ibr_position = 0;
	foreach ( $ibr_merge['parts'] as $ibr_part => $ibr_value ) {
		foreach ( $ibr_groups[ $ibr_part ] ?? array() as $ibr_row ) {
			$ibr_row['Handle']        = $ibr_target;
			// Optionen um eins nach hinten schieben (SCHLEPPI hat schon drei: Beschläge, Länge, Taklung).
			$ibr_row['Option4 Name']  = $ibr_row['Option3 Name'];
			$ibr_row['Option4 Value'] = $ibr_row['Option3 Value'];
			$ibr_row['Option3 Name']  = $ibr_row['Option2 Name'];
			$ibr_row['Option3 Value'] = $ibr_row['Option2 Value'];
			$ibr_row['Option2 Name']  = $ibr_row['Option1 Name'];
			$ibr_row['Option2 Value'] = $ibr_row['Option1 Value'];
			$ibr_row['Option1 Name']  = $ibr_merge['attr'];
			$ibr_row['Option1 Value'] = '' !== $ibr_row['Variant Price'] ? $ibr_value : '';
			if ( '' !== $ibr_row['Image Src'] ) {
				$ibr_row['Image Position'] = (string) ++$ibr_position;
			}
			$ibr_merged[] = $ibr_row;
		}
		unset( $ibr_groups[ $ibr_part ] );
	}
	if ( $ibr_merged ) {
		$ibr_merged[0]['Title'] = $ibr_merge['title'];
		$ibr_groups             = array( $ibr_target => $ibr_merged ) + $ibr_groups;
	}
}

// Demo-Produkte aus früheren Ständen entfernen; jetzt gibt es echte Produkte.
foreach ( wc_get_products( array( 'limit' => -1, 'status' => 'any', 'return' => 'ids', 'meta_key' => '_ibr_handle', 'meta_compare' => 'NOT EXISTS' ) ) as $ibr_old ) {
	wc_get_product( $ibr_old )->delete( true );
}

/* ---------- Produkte anlegen ---------- */

$ibr_count = 0;
foreach ( $ibr_groups as $ibr_handle => $ibr_rows ) {
	$ibr_main     = $ibr_rows[0];
	$ibr_variants = array_values( array_filter( $ibr_rows, fn( $r ) => '' !== $r['Variant Price'] ) );
	$ibr_images   = array_values( array_filter( $ibr_rows, fn( $r ) => '' !== $r['Image Src'] ) );
	usort( $ibr_images, fn( $a, $b ) => (int) $a['Image Position'] <=> (int) $b['Image Position'] );

	$ibr_existing = wc_get_products( array( 'limit' => 1, 'return' => 'ids', 'status' => 'any', 'meta_key' => '_ibr_handle', 'meta_value' => $ibr_handle ) );
	if ( $ibr_existing ) {
		continue;
	}

	$ibr_options = array();
	foreach ( array( 1, 2, 3, 4 ) as $ibr_i ) {
		$ibr_name = $ibr_main[ "Option{$ibr_i} Name" ] ?? '';
		if ( '' !== $ibr_name && 'Title' !== $ibr_name ) {
			$ibr_options[ $ibr_i ] = ibr_import_option_name( $ibr_name );
		}
	}
	$ibr_is_variable = $ibr_options && count( $ibr_variants ) > 1;

	$ibr_product = $ibr_is_variable ? new WC_Product_Variable() : new WC_Product_Simple();
	$ibr_product->set_name( $ibr_main['Title'] );
	$ibr_product->set_slug( $ibr_handle );
	$ibr_product->set_status( 'publish' );
	$ibr_product->set_description( wp_kses_post( $ibr_main['Body (HTML)'] ) );
	// Kurzbeschreibung unter dem Preis: die SEO-Beschreibung aus Shopify (kurz und passend),
	// sonst schneidet WordPress den Anfang der langen Beschreibung ab.
	if ( '' !== trim( $ibr_main['SEO Description'] ?? '' ) ) {
		$ibr_product->set_short_description( esc_html( trim( $ibr_main['SEO Description'] ) ) );
	}
	$ibr_product->set_category_ids( array( ibr_import_category_for( $ibr_main['Type'], $ibr_main['Title'], $ibr_cats ) ) );
	// Passt nicht ins Kleinpaket: Decken, Tassen, Poster und das Snackglas (Vorschlag, im Produkt änderbar).
	if ( $ibr_class_id && ( in_array( $ibr_main['Type'], array( 'Hundedecken', 'Tasse', 'Poster' ), true ) || 'hundeleckerlis-aufbewahrung' === $ibr_handle ) ) {
		$ibr_product->set_shipping_class_id( $ibr_class_id );
	}
	$ibr_fav = array_search( $ibr_handle, $ibr_favorites, true );
	$ibr_product->set_menu_order( false === $ibr_fav ? 100 + $ibr_count : $ibr_fav + 1 );

	if ( $ibr_is_variable ) {
		$ibr_attributes = array();
		foreach ( $ibr_options as $ibr_i => $ibr_label ) {
			$ibr_values = array_values( array_unique( array_filter( array_map( fn( $v ) => $v[ "Option{$ibr_i} Value" ], $ibr_variants ) ) ) );
			$ibr_attr   = new WC_Product_Attribute();
			$ibr_attr->set_name( $ibr_label );
			$ibr_attr->set_options( $ibr_values );
			$ibr_attr->set_visible( true );
			$ibr_attr->set_variation( true );
			$ibr_attributes[] = $ibr_attr;
		}
		$ibr_product->set_attributes( $ibr_attributes );
	} else {
		ibr_import_variant_data( $ibr_product, $ibr_variants[0] );
		ibr_import_sku( $ibr_product, $ibr_variants[0]['Variant SKU'] ?? '' );
	}

	$ibr_id = $ibr_product->save();
	update_post_meta( $ibr_id, '_ibr_handle', $ibr_handle );

	// Schlagwörter.
	$ibr_tags = array_filter( array_map( 'trim', explode( ',', $ibr_main['Tags'] ) ) );
	if ( $ibr_tags ) {
		wp_set_object_terms( $ibr_id, $ibr_tags, 'product_tag' );
	}

	// SEO (Rank Math liest diese Felder) und Zusatzhinweise.
	$ibr_meta = array(
		'rank_math_title'       => 'SEO Title',
		'rank_math_description' => 'SEO Description',
		'_ibr_pflege'           => 'Pflegehinweise (product.metafields.custom.pflegehinweise)',
		'_ibr_sicherheit'       => 'Warn- und Sicherheitshinweise (product.metafields.custom.warn_und_sicherheitshinweise)',
		'_ibr_groesse'          => 'Halsumfang messen (product.metafields.custom.halsumfang_messen)',
		'_ibr_laenge'           => 'Länge Handykette messen (product.metafields.custom.hilfe_bei_der_auswahl_der_laenge)',
	);
	foreach ( $ibr_meta as $ibr_key => $ibr_col ) {
		if ( '' !== trim( $ibr_main[ $ibr_col ] ?? '' ) ) {
			update_post_meta( $ibr_id, $ibr_key, sanitize_textarea_field( $ibr_main[ $ibr_col ] ) );
		}
	}

	// Fotos.
	$ibr_image_ids = array();
	$ibr_by_url    = array();
	foreach ( array_slice( $ibr_images, 0, $ibr_max_images ) as $ibr_img ) {
		$ibr_img_id = ibr_import_image( $ibr_img['Image Src'], $ibr_img['Image Alt Text'] ?: $ibr_main['Title'], $ibr_id );
		if ( $ibr_img_id ) {
			$ibr_image_ids[]                         = $ibr_img_id;
			$ibr_by_url[ $ibr_img['Image Src'] ] = $ibr_img_id;
		}
	}
	if ( $ibr_image_ids ) {
		$ibr_product = wc_get_product( $ibr_id );
		$ibr_product->set_image_id( array_shift( $ibr_image_ids ) );
		$ibr_product->set_gallery_image_ids( $ibr_image_ids );
		$ibr_product->save();
	}

	// Varianten.
	if ( $ibr_is_variable ) {
		foreach ( $ibr_variants as $ibr_row ) {
			$ibr_variation = new WC_Product_Variation();
			$ibr_variation->set_parent_id( $ibr_id );
			$ibr_attrs = array();
			foreach ( $ibr_options as $ibr_i => $ibr_label ) {
				$ibr_attrs[ sanitize_title( $ibr_label ) ] = $ibr_row[ "Option{$ibr_i} Value" ];
			}
			$ibr_variation->set_attributes( $ibr_attrs );
			ibr_import_variant_data( $ibr_variation, $ibr_row );
			ibr_import_sku( $ibr_variation, $ibr_row['Variant SKU'] ?? '' );
			if ( isset( $ibr_by_url[ $ibr_row['Variant Image'] ] ) ) {
				$ibr_variation->set_image_id( $ibr_by_url[ $ibr_row['Variant Image'] ] );
			}
			$ibr_variation->save();
		}
		WC_Product_Variable::sync( $ibr_id );
	}

	++$ibr_count;
	ibr_import_log( sprintf( 'Importiert: %s (%d Varianten, %d Fotos)', $ibr_main['Title'], count( $ibr_variants ), count( $ibr_by_url ) ) );
}

/* ---------- Beispiel-Farbpaletten und -Optionen (Plugin ibr-produktoptionen) ---------- */

/**
 * Variante eines Produkts mit einem bestimmten Eigenschaftswert finden (z. B. Stärke = 8 mm).
 *
 * @return int[]
 */
function ibr_import_variations_with( int $product_id, string $attr, string $value ): array {
	$ids = array();
	foreach ( wc_get_product( $product_id )->get_children() as $child ) {
		$variation = wc_get_product( $child );
		if ( $variation && $variation->get_attribute( $attr ) === $value ) {
			$ids[] = $child;
		}
	}
	return $ids;
}

function ibr_import_product_id( string $handle ): int {
	$ids = wc_get_products( array( 'limit' => 1, 'return' => 'ids', 'meta_key' => '_ibr_handle', 'meta_value' => $handle ) );
	return $ids ? (int) $ids[0] : 0;
}

if ( post_type_exists( 'ibr_farbe' ) && ! term_exists( 'paracord-beispiel', 'ibr_palette' ) ) {
	$ibr_hex = array(
		'Sand' => '#CDB894', 'Beige' => '#D8C7AA', 'Weiß' => '#F2F0EB', 'Schwarz' => '#222222',
		'Oliv' => '#6B6A3E', 'Guacamole' => '#8A9A5B', 'Tannengrün' => '#3F5147', 'Mint' => '#A8DCCB',
		'Hellblau' => '#9DB8DE', 'Flieder' => '#B9A6D3', 'Lila' => '#6A3D8F', 'Rosé' => '#D9A3A0',
		'Bordeaux' => '#7E1F2C', 'Rost' => '#984B2C', 'Cognac' => '#9C5B32', 'Neonpink' => '#FF3D8B',
		'Neonorange' => '#FF6A2B',
	);
	// Beispiel: 8 mm und 10 mm haben teils andere Farben. Eine Farbe kann in mehreren Paletten stecken.
	$ibr_palettes = array(
		'paracord-beispiel' => array( 'Paracord (Beispielfarben)', array_keys( $ibr_hex ) ),
		'seil-10-mm-beispiel' => array( 'Seil 10 mm (Beispielfarben)', array( 'Sand', 'Beige', 'Weiß', 'Schwarz', 'Oliv', 'Guacamole', 'Tannengrün', 'Hellblau', 'Bordeaux', 'Cognac' ) ),
		'seil-8-mm-beispiel'  => array( 'Seil 8 mm (Beispielfarben)', array( 'Sand', 'Beige', 'Schwarz', 'Oliv', 'Mint', 'Flieder', 'Rosé', 'Rost', 'Neonpink', 'Neonorange' ) ),
	);
	$ibr_color_ids = array();
	$ibr_order     = 0;
	foreach ( $ibr_hex as $ibr_name => $ibr_value ) {
		$ibr_color_ids[ $ibr_name ] = wp_insert_post(
			array( 'post_type' => 'ibr_farbe', 'post_status' => 'publish', 'post_title' => $ibr_name, 'menu_order' => $ibr_order++ )
		);
		update_post_meta( $ibr_color_ids[ $ibr_name ], '_ibr_fw_hex', $ibr_value );
	}
	foreach ( $ibr_palettes as $ibr_slug => list( $ibr_title, $ibr_names ) ) {
		$ibr_term = wp_insert_term( $ibr_title, 'ibr_palette', array( 'slug' => $ibr_slug ) );
		foreach ( $ibr_names as $ibr_name ) {
			wp_set_object_terms( $ibr_color_ids[ $ibr_name ], (int) $ibr_term['term_id'], 'ibr_palette', true );
		}
	}
	ibr_import_log( 'Beispiel-Farbpaletten angelegt (Paracord, Seil 8 mm, Seil 10 mm).' );

	$ibr_palette = static fn( string $slug ) => (int) get_term_by( 'slug', $slug, 'ibr_palette' )->term_id;

	// FRIENDSHIP: eine Palette, Anzahl der Farben aus der Variante „Anzahl Farben“.
	$ibr_id = ibr_import_product_id( 'hundehalsband-friendship' );
	if ( $ibr_id ) {
		update_post_meta( $ibr_id, '_ibr_fw_palette', $ibr_palette( 'paracord-beispiel' ) );
		update_post_meta( $ibr_id, '_ibr_fw_slots', 3 );
		update_post_meta( $ibr_id, '_ibr_fw_slot_attr', 'Anzahl Farben' );
	}

	// Leinen mit Stärke-Auswahl: Farben und Längen-Aufpreis hängen von der Stärke ab.
	// Längen aus den Produktangaben im Shop; Zwischenschritte und Höchstlänge sind Annahmen.
	$ibr_leashes = array(
		'hundeleine-lotte'     => array( 'standard' => 200, 'steps' => '225, 250' ),
		'hundeleine-bella'     => array( 'standard' => 150, 'steps' => '175, 200' ),
		'hundeleine-retriever' => array( 'standard' => 230, 'steps' => '255, 280' ),
		'hundeleine-schleppi'  => array(), // Länge (5, 8, 10 m) ist schon eine eigene Auswahl.
		'erweiterung-bella'    => array(), // feste Länge 1,00 m
	);
	// BELLA: Hinweis auf die passende Erweiterung (WooCommerce „Zusatzverkäufe“).
	$ibr_bella = ibr_import_product_id( 'hundeleine-bella' );
	$ibr_ext   = ibr_import_product_id( 'erweiterung-bella' );
	if ( $ibr_bella && $ibr_ext ) {
		$ibr_p = wc_get_product( $ibr_bella );
		$ibr_p->set_upsell_ids( array( $ibr_ext ) );
		$ibr_p->update_meta_data( '_ibr_addon_text', 'Verlängere deine BELLA mit der Erweiterung auf 2,50 m – einfach einhaken.' );
		$ibr_p->save();
	}

	foreach ( $ibr_leashes as $ibr_handle => $ibr_len ) {
		$ibr_id = ibr_import_product_id( $ibr_handle );
		if ( ! $ibr_id ) {
			continue;
		}
		update_post_meta( $ibr_id, '_ibr_fw_slots', 2 );
		update_post_meta( $ibr_id, '_ibr_fw_labels', 'Seilfarbe, Wicklung' );
		foreach ( array( '8 mm' => array( 'seil-8-mm-beispiel', '2.75' ), '10 mm' => array( 'seil-10-mm-beispiel', '3.00' ) ) as $ibr_staerke => list( $ibr_slug, $ibr_rate ) ) {
			foreach ( ibr_import_variations_with( $ibr_id, 'Stärke', $ibr_staerke ) as $ibr_var ) {
				update_post_meta( $ibr_var, '_ibr_fw_palette', $ibr_palette( $ibr_slug ) );
				update_post_meta( $ibr_var, '_ibr_len_surcharge', $ibr_rate );
			}
		}
		ibr_fw_refresh_variation_flag( $ibr_id );
		// SCHLEPPI: Wicklung gibt es nur mit Taklung.
		update_post_meta( $ibr_id, '_ibr_fw_slot_if', 'hundeleine-schleppi' === $ibr_handle ? '2: Taklung (statt Knoten am Ende) = Ja' : '' );

		// Kurze Texte auf den Stärke-Karten, aus den FAQ (im Produkt unter „Auswahl-Texte“ änderbar).
		update_post_meta( $ibr_id, '_ibr_opt_desc', "8 mm: schmaler & filigraner\n10 mm: kräftiger, liegt voller in der Hand" );

		// Längenwahl: Standardlänge, zwei längere Stufen oder Wunschlänge ab Standard;
		// Aufpreis je angefangene 25 cm (8 mm 2,75 €, 10 mm 3,00 €).
		if ( $ibr_len ) {
			update_post_meta( $ibr_id, '_ibr_len_standard', $ibr_len['standard'] );
			update_post_meta( $ibr_id, '_ibr_len_steps', $ibr_len['steps'] );
			update_post_meta( $ibr_id, '_ibr_len_custom', 'yes' );
			update_post_meta( $ibr_id, '_ibr_len_min', $ibr_len['standard'] );
			update_post_meta( $ibr_id, '_ibr_len_max', 500 );
			update_post_meta( $ibr_id, '_ibr_len_surcharge', '3.00' );
			update_post_meta( $ibr_id, '_ibr_len_step_cm', 25 );
		}
	}
}

ibr_import_log( "Success: Import fertig, $ibr_count neue Produkte." );
