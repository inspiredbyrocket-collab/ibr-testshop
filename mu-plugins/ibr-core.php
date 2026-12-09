<?php
/**
 * Plugin Name: Inspired by Rocket – Kern
 * Description: Grundeinstellungen des Shops, unabhängig vom Theme. Wird automatisch geladen (Must-Use-Plugin).
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Author: Inspired by Rocket
 *
 * @package ibr-core
 */

defined( 'ABSPATH' ) || exit;

// Entwicklungsumgebung hinter einem HTTPS-Proxy (z. B. GitHub Codespaces):
// WordPress erkennt HTTPS sonst nicht und leitet endlos um.
// Nur lokal aktiv; auf Test- und Live-Server regelt das der Hoster.
if (
	'local' === wp_get_environment_type()
	&& isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] )
	&& 'https' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] )
) {
	$_SERVER['HTTPS'] = 'on';
}

// Öffentliche Adresse der Entwicklungsumgebung (z. B. Codespaces), gesetzt von scripts/dev-setup.sh.
// Überschreibt die Adresse, die wp-env vorgibt (http://localhost:8888).
if ( 'local' === wp_get_environment_type() && defined( 'IBR_PUBLIC_URL' ) && IBR_PUBLIC_URL ) {
	$ibr_public_url = static fn(): string => untrailingslashit( (string) IBR_PUBLIC_URL );
	add_filter( 'option_home', $ibr_public_url, 99 );
	add_filter( 'option_siteurl', $ibr_public_url, 99 );
}

// Dateien nicht über den WordPress-Editor ändern lassen; Änderungen laufen über Git.
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
	define( 'DISALLOW_FILE_EDIT', true );
}

// XML-RPC wird nicht gebraucht und ist ein häufiges Angriffsziel.
add_filter( 'xmlrpc_enabled', '__return_false' );

// WordPress-Version nicht im Quelltext verraten.
remove_action( 'wp_head', 'wp_generator' );

// Auf der Testumgebung niemals von Suchmaschinen indexieren lassen.
add_filter(
	'wp_robots',
	static function ( array $robots ): array {
		if ( 'production' !== wp_get_environment_type() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}
);

/**
 * Zusätzliche Reiter auf der Produktseite: Pflege, Sicherheit, Größe/Länge.
 * Die Texte stehen als Produktfelder (_ibr_pflege, _ibr_sicherheit, _ibr_groesse, _ibr_laenge).
 */
add_filter(
	'woocommerce_product_tabs',
	static function ( array $tabs ): array {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return $tabs;
		}

		$extra = array(
			'_ibr_groesse'    => array( 'ibr_groesse', 'Halsumfang', 15 ),
			'_ibr_laenge'     => array( 'ibr_laenge', 'Länge', 16 ),
			'_ibr_pflege'     => array( 'ibr_pflege', 'Pflege', 25 ),
			'_ibr_sicherheit' => array( 'ibr_sicherheit', 'Sicherheit', 30 ),
		);

		foreach ( $extra as $meta => list( $key, $title, $priority ) ) {
			$text = get_post_meta( $product->get_id(), $meta, true );
			if ( '' === trim( (string) $text ) ) {
				continue;
			}
			$tabs[ $key ] = array(
				'title'    => $title,
				'priority' => $priority,
				'callback' => static function () use ( $text ): void {
					echo wp_kses_post( wpautop( $text ) );
				},
			);
		}
		return $tabs;
	}
);

/**
 * Reiter kurz benennen (passen so auf dem Handy nebeneinander) und die doppelten
 * Überschriften in den Reitern weglassen – der Reiter sagt schon, worum es geht.
 */
add_filter(
	'woocommerce_product_tabs',
	static function ( array $tabs ): array {
		global $product;
		if ( isset( $tabs['description'] ) ) {
			$tabs['description']['title'] = 'Beschreibung';
		}
		if ( isset( $tabs['additional_information'] ) ) {
			$tabs['additional_information']['title'] = 'Details';
		}
		if ( isset( $tabs['reviews'] ) && $product instanceof WC_Product ) {
			$tabs['reviews']['title'] = sprintf( 'Bewertungen (%d)', $product->get_review_count() );
		}
		return $tabs;
	},
	99
);
add_filter( 'woocommerce_product_description_heading', '__return_empty_string' );
add_filter( 'woocommerce_product_additional_information_heading', '__return_empty_string' );

/**
 * Fotos, die nur als Verweis existieren (Browser-Testshop), direkt von ihrer Quelle laden.
 */
add_filter(
	'wp_get_attachment_url',
	static function ( $url, $id ) {
		$remote = get_post_meta( $id, '_ibr_remote_url', true );
		return $remote ? $remote : $url;
	},
	10,
	2
);
add_filter(
	'wp_calculate_image_srcset',
	static function ( $sources, $size, $src, $meta, $id ) {
		return get_post_meta( $id, '_ibr_remote_url', true ) ? false : $sources;
	},
	10,
	5
);

/* ---------------------------------------------------------------------------
 * Kontaktformular [ibr_kontaktformular]
 * Jede Nachricht wird als „Nachricht“ im Shop gespeichert (Verwaltung → Nachrichten)
 * und per E-Mail an die Shop-Adresse geschickt (Einstellung ibr_contact_email).
 * Schutz vor Spam: Sicherheits-Token, verstecktes Feld und Mindest-Ausfüllzeit.
 * ------------------------------------------------------------------------- */

add_action(
	'init',
	static function (): void {
		register_post_type(
			'ibr_nachricht',
			array(
				'labels'          => array(
					'name'          => 'Nachrichten',
					'singular_name' => 'Nachricht',
					'menu_name'     => 'Nachrichten',
				),
				'public'          => false,
				'show_ui'         => true,
				'menu_icon'       => 'dashicons-email-alt',
				'menu_position'   => 58,
				'supports'        => array( 'title', 'editor' ),
				'capability_type' => 'page',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
			)
		);
	}
);

/**
 * Formular absenden: prüfen, speichern, E-Mail senden, zurück zur Seite.
 */
add_action(
	'template_redirect',
	static function (): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce wird unten geprüft.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['ibr_kontakt'] ) ) {
			return;
		}
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/kontakt/' );
		$back = remove_query_arg( array( 'gesendet', 'fehler' ), $back );

		$name    = sanitize_text_field( wp_unslash( $_POST['ibr_name'] ?? '' ) );
		$email   = sanitize_email( wp_unslash( $_POST['ibr_email'] ?? '' ) );
		$message = sanitize_textarea_field( wp_unslash( $_POST['ibr_nachricht'] ?? '' ) );
		$started = (int) ( $_POST['ibr_start'] ?? 0 );
		$trap    = (string) ( $_POST['ibr_website'] ?? '' );
		// phpcs:enable

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_ibr_kontakt_nonce'] ?? '' ) ), 'ibr_kontakt' ) ) {
			wp_safe_redirect( add_query_arg( 'fehler', 'sitzung', $back ) . '#kontakt' );
			exit;
		}
		// Spam: verstecktes Feld ausgefüllt oder in unter 3 Sekunden abgeschickt → still ignorieren.
		if ( '' !== $trap || ( $started && time() - $started < 3 ) ) {
			wp_safe_redirect( add_query_arg( 'gesendet', '1', $back ) . '#kontakt' );
			exit;
		}
		if ( '' === $name || ! is_email( $email ) || mb_strlen( $message ) < 5 ) {
			wp_safe_redirect( add_query_arg( 'fehler', 'angaben', $back ) . '#kontakt' );
			exit;
		}

		wp_insert_post(
			array(
				'post_type'    => 'ibr_nachricht',
				'post_status'  => 'private',
				'post_title'   => sprintf( '%s <%s>', $name, $email ),
				'post_content' => $message,
			)
		);

		$to = get_option( 'ibr_contact_email', get_option( 'admin_email' ) );
		wp_mail(
			$to,
			'Kontaktanfrage von ' . $name,
			$message . "\n\n— " . $name . ' <' . $email . '>',
			array( 'Reply-To: ' . $name . ' <' . $email . '>' )
		);

		wp_safe_redirect( add_query_arg( 'gesendet', '1', $back ) . '#kontakt' );
		exit;
	}
);

add_shortcode(
	'ibr_kontaktformular',
	static function (): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nur Anzeige nach Weiterleitung.
		$sent  = isset( $_GET['gesendet'] );
		$error = sanitize_key( wp_unslash( $_GET['fehler'] ?? '' ) );
		// phpcs:enable
		$notice = '';
		if ( $sent ) {
			$notice = '<p class="ibr-contact__notice is-success" role="status">Danke für deine Nachricht! Wir melden uns so schnell wie möglich bei dir.</p>';
		} elseif ( 'angaben' === $error ) {
			$notice = '<p class="ibr-contact__notice is-error" role="alert">Bitte gib deinen Namen, eine gültige E-Mail-Adresse und deine Nachricht an.</p>';
		} elseif ( $error ) {
			$notice = '<p class="ibr-contact__notice is-error" role="alert">Das hat leider nicht geklappt. Bitte lade die Seite neu und versuche es noch einmal.</p>';
		}

		ob_start();
		?>
		<form class="ibr-contact__form" id="kontakt" method="post" action="">
			<?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fester Text oben. ?>
			<label for="ibr_name" class="screen-reader-text">Name</label>
			<input type="text" id="ibr_name" name="ibr_name" placeholder="Name" autocomplete="name" required>
			<label for="ibr_email" class="screen-reader-text">E-Mail</label>
			<input type="email" id="ibr_email" name="ibr_email" placeholder="E-Mail" autocomplete="email" required>
			<label for="ibr_nachricht" class="screen-reader-text">Nachricht</label>
			<textarea id="ibr_nachricht" name="ibr_nachricht" rows="7" placeholder="Nachricht" required minlength="5"></textarea>
			<div class="ibr-contact__trap" aria-hidden="true"><label for="ibr_website">Website</label><input type="text" id="ibr_website" name="ibr_website" tabindex="-1" autocomplete="off"></div>
			<input type="hidden" name="ibr_start" value="<?php echo esc_attr( (string) time() ); ?>">
			<input type="hidden" name="ibr_kontakt" value="1">
			<?php wp_nonce_field( 'ibr_kontakt', '_ibr_kontakt_nonce' ); ?>
			<p class="ibr-contact__privacy">Mit dem Absenden verwenden wir deine Angaben, um deine Anfrage zu beantworten. Mehr dazu in der <a href="<?php echo esc_url( home_url( '/datenschutz/' ) ); ?>">Datenschutzerklärung</a>.</p>
			<button type="submit" class="wp-element-button ibr-contact__submit">Nachricht senden</button>
		</form>
		<?php
		return (string) ob_get_clean();
	}
);
