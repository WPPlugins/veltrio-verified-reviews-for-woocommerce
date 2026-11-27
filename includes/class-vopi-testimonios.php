<?php
/**
 * Testimonios de Google (u otras plataformas de negocio) — como SECCIÓN APARTE.
 *
 * POR QUÉ ESTO NO SON RESEÑAS DE PRODUCTO, Y ES DELIBERADO
 *
 * Las reseñas de Google son del NEGOCIO, no de un producto, y no tienen un pedido detrás en
 * esta tienda. Por eso NO pueden llevar el sello «Compra verificada» ni mezclarse con las
 * reseñas de producto: ponerles ese sello sería la mentira que todo el plugin existe para no
 * hacer. Se enseñan en su propia sección, **claramente marcadas como opiniones de Google, con
 * enlace al perfil** — que es lo que Google exige para reusarlas.
 *
 * CÓMO SE TRAEN
 *
 * El comerciante pone su clave de Google Places y su Place ID, y se traen las que Google
 * devuelve por su API (hasta 5, las que Google decide). No se filtran ni se editan: se
 * muestran tal cual, con su autor y su nota. También se pueden meter a mano.
 *
 * 🔑 Solo se llama a Google cuando el comerciante lo pide a propósito (su clave, su botón). El
 * núcleo de opiniones de producto sigue sin llamadas externas; esto es una función aparte y
 * opcional.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Testimonios {

	/** Donde se guardan los testimonios. */
	const OPCION = 'vopi_testimonios';

	/** El shortcode para pintarlos. */
	const SHORTCODE = 'veltrio_opiniones_google';

	/** Permiso para gestionar el widget. */
	const CAP = 'manage_options';

	public function __construct() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		add_action( 'admin_menu', array( $this, 'menu' ), 62 );
		add_action( 'admin_post_vopi_google', array( $this, 'guardar_desde_panel' ) );
	}

	/** Pantalla «Testimonios de Google» bajo el menú de Opina. */
	public function menu() {
		add_submenu_page(
			VOPI_Settings::PAGE_SLUG,
			__( 'Testimonios de Google', 'veltrio-verified-reviews-for-woocommerce' ),
			__( 'Testimonios de Google', 'veltrio-verified-reviews-for-woocommerce' ),
			self::CAP,
			'vopi-google',
			array( $this, 'pantalla' )
		);
	}

	/** La pantalla: clave + Place ID, botón de traer, la lista y el shortcode. */
	public function pantalla() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$aviso = get_transient( 'vopi_google_aviso' );
		delete_transient( 'vopi_google_aviso' );
		$key   = (string) get_option( 'vopi_google_key', '' );
		$place = (string) get_option( 'vopi_google_place', '' );
		$lista = self::lista();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Testimonios de Google', 'veltrio-verified-reviews-for-woocommerce' ); ?></h1>
			<p style="max-width:680px;">
				<?php esc_html_e( 'Trae las opiniones de tu negocio en Google y enséñalas en una sección aparte. NO son reseñas de producto: no llevan sello de compra verificada y salen marcadas como opiniones de Google, con enlace, que es lo que Google exige.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
			</p>
			<?php if ( $aviso ) : ?>
				<div class="notice notice-<?php echo esc_attr( $aviso['tipo'] ); ?> inline" style="margin:12px 0;"><p><?php echo esc_html( $aviso['texto'] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vopi_google">
				<?php wp_nonce_field( 'vopi_google' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gkey"><?php esc_html_e( 'Clave de Google Places', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="gkey" name="google_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gplace"><?php esc_html_e( 'Place ID del negocio', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="gplace" name="google_place" value="<?php echo esc_attr( $place ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Lo encuentras en el buscador de Place ID de Google.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button( __( 'Traer opiniones de Google', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
			</form>

			<h2><?php printf( /* translators: %d: número de testimonios guardados. */ esc_html__( 'Testimonios guardados: %d', 'veltrio-verified-reviews-for-woocommerce' ), count( $lista ) ); ?></h2>
			<?php if ( ! empty( $lista ) ) : ?>
				<p><?php esc_html_e( 'Pégalo donde quieras que salgan (una página, la portada…):', 'veltrio-verified-reviews-for-woocommerce' ); ?>
					<code>[<?php echo esc_html( self::SHORTCODE ); ?>]</code></p>
				<ul style="list-style:disc;margin-left:20px;">
					<?php foreach ( array_slice( $lista, 0, 10 ) as $t ) : ?>
						<li><strong><?php echo esc_html( $t['autor'] ); ?></strong> (<?php echo (int) $t['nota']; ?>★): <?php echo esc_html( wp_trim_words( $t['texto'], 16 ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Guarda la clave/place y trae de Google. */
	public function guardar_desde_panel() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sin permisos.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}
		check_admin_referer( 'vopi_google' );

		$key   = isset( $_POST['google_key'] ) ? sanitize_text_field( wp_unslash( $_POST['google_key'] ) ) : '';
		$place = isset( $_POST['google_place'] ) ? sanitize_text_field( wp_unslash( $_POST['google_place'] ) ) : '';
		update_option( 'vopi_google_key', $key, false );
		update_option( 'vopi_google_place', $place, false );

		$r = self::traer_de_google( $key, $place );
		if ( is_wp_error( $r ) ) {
			set_transient( 'vopi_google_aviso', array( 'tipo' => 'error', 'texto' => $r->get_error_message() ), 60 );
		} else {
			set_transient( 'vopi_google_aviso', array(
				'tipo'  => 'success',
				'texto' => sprintf(
					/* translators: %d: número de testimonios nuevos. */
					_n( 'Se ha traído %d testimonio nuevo de Google.', 'Se han traído %d testimonios nuevos de Google.', (int) $r, 'veltrio-verified-reviews-for-woocommerce' ),
					(int) $r
				),
			), 60 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vopi-google' ) );
		exit;
	}

	/**
	 * La lista guardada de testimonios.
	 *
	 * @return array<int,array>
	 */
	public static function lista() {
		$l = get_option( self::OPCION, array() );
		return is_array( $l ) ? $l : array();
	}

	/**
	 * Convierte la respuesta de la API de Google Places en testimonios nuestros.
	 *
	 * Está separado del HTTP para poder probarlo con una respuesta de ejemplo. No inventa: si
	 * Google no manda reseñas, devuelve lista vacía. No se fía de nada raro: recorta el número
	 * de estrellas a 1-5 y descarta lo que no tenga texto.
	 *
	 * @param string|array $respuesta JSON de Google (o ya decodificado).
	 * @return array<int,array{autor:string,nota:int,texto:string,fecha:int,fuente:string,url:string}>
	 */
	public static function desde_google( $respuesta ) {
		$datos = is_array( $respuesta ) ? $respuesta : json_decode( (string) $respuesta, true );
		if ( ! is_array( $datos ) || empty( $datos['result']['reviews'] ) || ! is_array( $datos['result']['reviews'] ) ) {
			return array();
		}
		$perfil = isset( $datos['result']['url'] ) ? (string) $datos['result']['url'] : '';

		$out = array();
		foreach ( $datos['result']['reviews'] as $rev ) {
			if ( ! is_array( $rev ) ) {
				continue;
			}
			$texto = isset( $rev['text'] ) ? trim( wp_strip_all_tags( (string) $rev['text'] ) ) : '';
			if ( '' === $texto ) {
				continue; // una reseña sin texto no aporta como testimonio
			}
			$nota = isset( $rev['rating'] ) ? (int) $rev['rating'] : 0;
			$nota = max( 1, min( 5, $nota ) );

			$out[] = array(
				'autor'  => isset( $rev['author_name'] ) ? sanitize_text_field( (string) $rev['author_name'] ) : __( 'Cliente de Google', 'veltrio-verified-reviews-for-woocommerce' ),
				'nota'   => $nota,
				'texto'  => $texto,
				'fecha'  => isset( $rev['time'] ) ? (int) $rev['time'] : 0,
				'fuente' => 'Google',
				// Enlace: el del autor si viene, si no el del perfil del negocio. Google pide
				// que se pueda volver al origen.
				'url'    => isset( $rev['author_url'] ) ? esc_url_raw( (string) $rev['author_url'] ) : esc_url_raw( $perfil ),
			);
		}
		return $out;
	}

	/**
	 * Trae los testimonios de Google y los guarda (sin duplicar). Devuelve cuántos nuevos.
	 *
	 * @param string $api_key  Clave de Google Places.
	 * @param string $place_id Place ID del negocio.
	 * @return int|WP_Error
	 */
	public static function traer_de_google( $api_key, $place_id ) {
		$api_key  = trim( (string) $api_key );
		$place_id = trim( (string) $place_id );
		if ( '' === $api_key || '' === $place_id ) {
			return new WP_Error( 'faltan_datos', __( 'Falta la clave de Google o el Place ID.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		$url = add_query_arg(
			array(
				'place_id' => rawurlencode( $place_id ),
				'fields'   => 'reviews,url,name',
				'language' => 'es',
				'key'      => rawurlencode( $api_key ),
			),
			'https://maps.googleapis.com/maps/api/place/details/json'
		);

		$resp = wp_remote_get( $url, array( 'timeout' => 12 ) );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$cuerpo = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $cuerpo ) || ( isset( $cuerpo['status'] ) && 'OK' !== $cuerpo['status'] ) ) {
			$motivo = isset( $cuerpo['error_message'] ) ? $cuerpo['error_message'] : ( isset( $cuerpo['status'] ) ? $cuerpo['status'] : 'respuesta no válida' );
			return new WP_Error( 'google_error', sprintf( /* translators: %s: motivo. */ __( 'Google no devolvió reseñas: %s', 'veltrio-verified-reviews-for-woocommerce' ), $motivo ) );
		}

		return self::fusionar( self::desde_google( $cuerpo ) );
	}

	/**
	 * Añade testimonios nuevos a la lista, sin repetir (por autor+texto). Devuelve cuántos.
	 *
	 * @param array $nuevos Testimonios.
	 * @return int
	 */
	public static function fusionar( $nuevos ) {
		$lista  = self::lista();
		$huellas = array();
		foreach ( $lista as $t ) {
			$huellas[ self::huella( $t ) ] = true;
		}
		$anadidos = 0;
		foreach ( (array) $nuevos as $t ) {
			$h = self::huella( $t );
			if ( isset( $huellas[ $h ] ) ) {
				continue;
			}
			$huellas[ $h ] = true;
			$lista[]       = $t;
			$anadidos++;
		}
		if ( $anadidos > 0 ) {
			update_option( self::OPCION, $lista, false );
		}
		return $anadidos;
	}

	/** Huella de un testimonio para no repetirlo. */
	protected static function huella( $t ) {
		return md5( strtolower( ( isset( $t['autor'] ) ? $t['autor'] : '' ) . '|' . ( isset( $t['texto'] ) ? $t['texto'] : '' ) ) );
	}

	/**
	 * El shortcode: pinta los testimonios como sección de Google, no como reseñas de producto.
	 *
	 * @return string
	 */
	public static function render() {
		$lista = self::lista();
		if ( empty( $lista ) ) {
			return '';
		}

		$html  = '<section class="vopi-google" style="max-width:900px;margin:24px auto;">';
		$html .= '<h3 style="display:flex;align-items:center;gap:8px;font-size:18px;margin:0 0 14px;">'
			. '<span aria-hidden="true" style="font-weight:700;">G</span> '
			. esc_html__( 'Opiniones de nuestros clientes en Google', 'veltrio-verified-reviews-for-woocommerce' ) . '</h3>';
		$html .= '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;">';

		foreach ( $lista as $t ) {
			$nota  = isset( $t['nota'] ) ? (int) $t['nota'] : 5;
			$autor = isset( $t['autor'] ) ? $t['autor'] : '';
			$texto = isset( $t['texto'] ) ? $t['texto'] : '';
			$url   = isset( $t['url'] ) ? $t['url'] : '';
			$estrellas = str_repeat( '★', max( 0, min( 5, $nota ) ) ) . str_repeat( '☆', 5 - max( 0, min( 5, $nota ) ) );

			$html .= '<div style="border:1px solid #e0e0e0;border-radius:10px;padding:14px;background:#fff;">';
			$html .= '<div style="color:#f5b400;font-size:15px;letter-spacing:1px;">' . esc_html( $estrellas ) . '</div>';
			$html .= '<p style="margin:8px 0;font-size:14px;color:#333;line-height:1.5;">' . esc_html( $texto ) . '</p>';
			$html .= '<p style="margin:0;font-size:13px;color:#666;"><strong>' . esc_html( $autor ) . '</strong>';
			if ( $url ) {
				$html .= ' · <a href="' . esc_url( $url ) . '" target="_blank" rel="nofollow noopener">' . esc_html__( 'en Google', 'veltrio-verified-reviews-for-woocommerce' ) . '</a>';
			} else {
				$html .= ' · ' . esc_html__( 'en Google', 'veltrio-verified-reviews-for-woocommerce' );
			}
			$html .= '</p></div>';
		}

		$html .= '</div>';
		$html .= '<p style="margin:12px 0 0;font-size:12px;color:#999;">'
			. esc_html__( 'Opiniones publicadas por clientes en Google sobre nuestro negocio. No son reseñas de producto ni de compra verificada.', 'veltrio-verified-reviews-for-woocommerce' )
			. '</p>';
		$html .= '</section>';

		return $html;
	}
}
