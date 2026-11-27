<?php
/**
 * La página pública que exige el artículo 20.4 del TRLGDCU. GRATIS: cumplir la ley no es de
 * pago. Antes estaba tras el Pro; se sacó a propósito, porque dejar a una tienda ilegal salvo
 * que pague sería cobrar por la ley.
 *
 * QUÉ ES
 *
 * Una página de la tienda, generada por el plugin y rellenada con los datos REALES de esa
 * tienda, que explica cómo se recogen y se procesan las opiniones. Es exactamente lo que
 * pide el art. 20.4: «información clara sobre la manera en que se procesan las reseñas» y
 * sobre si el empresario «garantiza o no» que vienen de compradores reales.
 *
 * POR QUÉ ES LO QUE MÁS VALE DEL PRO
 *
 * No es una función para el comerciante: **es un argumento de venta que el comerciante usa
 * con sus clientes**. Quien duda de si las reseñas de una tienda son de verdad entra aquí y
 * lo ve, con cifras que puede contrastar mirando las propias reseñas.
 *
 * Y ningún competidor puede copiarla sin rehacer su producto: para poder decir «todas
 * proceden de compras verificadas» hay que saber, de cada opinión, de qué pedido salió.
 * Judge.me y Loox guardan las reseñas en su servidor; CusRev y Site Reviews no atan la
 * reseña a la fecha del pedido. Aquí ese dato existe desde que la opinión entra.
 *
 * 🔑 NINGUNA CIFRA ES DECORATIVA. Todas salen de contar lo que hay en la base de datos, y si
 * un dato no se puede calcular **no se pinta**, en vez de rellenarlo con algo verosímil.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Transparencia {

	/** El shortcode, por si el comerciante prefiere ponerlo en una página suya. */
	const SHORTCODE = 'veltrio_opiniones_transparencia';

	public function __construct() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Crea la página si no existe y devuelve su id.
	 *
	 * @return int|WP_Error
	 */
	public static function crear_pagina() {
		// CUMPLIR LA LEY NO ES DE PAGO. La página del art. 20.4 se crea también en la versión
		// gratuita: dejar a una tienda ilegal salvo que pague sería cobrar por la ley. El Pro
		// se gana con lo que trae ventas —responder, cupón, avisos—, no con lo que la obliga
		// la norma. Solo se pide el permiso de WordPress para crear páginas.
		if ( ! current_user_can( 'publish_pages' ) ) {
			return new WP_Error( 'sin_permisos', __( 'No tienes permisos para crear páginas.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		$ya = (int) get_option( VOPI_Cumplimiento::OPCION_PAGINA, 0 );
		if ( $ya > 0 && 'publish' === get_post_status( $ya ) ) {
			return $ya;   // Ya está. No se crean dos.
		}

		$id = wp_insert_post(
			array(
				'post_title'   => __( 'Cómo funcionan nuestras opiniones', 'veltrio-verified-reviews-for-woocommerce' ),
				'post_name'    => 'como-funcionan-nuestras-opiniones',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				// El contenido es el shortcode, no el texto: así las cifras se recalculan
				// solas. Una página con los números escritos a mano envejece en una semana y
				// se convierte en lo contrario de lo que pretende.
				'post_content' => '[' . self::SHORTCODE . ']',
			)
		);

		if ( ! is_wp_error( $id ) && $id ) {
			update_option( VOPI_Cumplimiento::OPCION_PAGINA, (int) $id, false );
		}

		return $id;
	}

	/**
	 * El contenido de la página.
	 *
	 * @return string
	 */
	public static function render() {
		$e = VOPI_Cumplimiento::revisar();
		$s = VOPI_Settings::get_settings();

		$html  = '<div class="vopi-transparencia" style="max-width:680px;line-height:1.6;">';
		$html .= '<p>' . esc_html__( 'Estas son las opiniones de nuestros clientes y así es como las recogemos.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';

		// ── Las cifras. Todas contadas, ninguna estimada. ─────────────────────
		$html .= '<ul style="list-style:disc;margin:16px 0 16px 20px;">';

		$html .= '<li>' . sprintf(
			/* translators: %d: número de opiniones. */
			esc_html( _n( '%d opinión publicada.', '%d opiniones publicadas.', $e['total'], 'veltrio-verified-reviews-for-woocommerce' ) ),
			(int) $e['total']
		) . '</li>';

		// La frase cambia según los datos: si hay opiniones de origen desconocido NO se dice
		// «todas», se dice cuántas sí y cuántas no. Es el punto entero de esta página.
		if ( $e['total'] > 0 && 0 === $e['sin_prueba'] ) {
			$html .= '<li><strong>' . esc_html__( 'Todas proceden de una compra verificada en esta tienda.', 'veltrio-verified-reviews-for-woocommerce' ) . '</strong> ';
			// El «enlace personal» solo se afirma si TODAS se recogieron asi. Si alguna se acredito comprobandola contra un pedido ya existente, se dice eso. La pagina legal no describe un metodo que no se uso.
			if ( isset( $e['con_enlace'] ) && $e['con_enlace'] === $e['total'] ) {
				$html .= esc_html__( 'Cada una se recogió con un enlace personal enviado al correo del pedido, válido solo para ese pedido.', 'veltrio-verified-reviews-for-woocommerce' );
			} else {
				$html .= esc_html__( 'Cada una está comprobada contra el pedido pagado del que procede.', 'veltrio-verified-reviews-for-woocommerce' );
			}
			$html .= '</li>';
		} elseif ( $e['total'] > 0 ) {
			$html .= '<li>' . sprintf(
				/* translators: 1: verificadas, 2: total. */
				esc_html__( '%1$d de %2$d proceden de una compra verificada, recogidas con un enlace personal enviado al correo del pedido.', 'veltrio-verified-reviews-for-woocommerce' ),
				(int) $e['con_prueba'],
				(int) $e['total']
			) . '</li>';
		}

		$dias = VOPI_Cumplimiento::dias_medios();
		if ( null !== $dias ) {
			$html .= '<li>' . sprintf(
				/* translators: %s: número de días. */
				esc_html__( 'De media, nuestros clientes opinan %s días después de recibir su pedido.', 'veltrio-verified-reviews-for-woocommerce' ),
				esc_html( number_format_i18n( $dias, 1 ) )
			) . '</li>';
		}

		if ( $e['ventana'] > 0 ) {
			$html .= '<li>' . sprintf(
				/* translators: %d: días. */
				esc_html__( 'No pedimos opinión pasados %d días desde la compra, que es el plazo que marca la normativa española de reseñas.', 'veltrio-verified-reviews-for-woocommerce' ),
				(int) $e['ventana']
			) . '</li>';
		}

		// El cupón, si lo hay. Es la frase que más confianza da y la que más se calla la
		// competencia: decir en voz alta que el descuento NO depende de la nota.
		if ( ! empty( $s['cupon_activo'] ) && 'yes' === $s['cupon_activo'] ) {
			$html .= '<li><strong>' . esc_html__( 'Damos un descuento por opinar, y se envía igual sea cual sea la valoración.', 'veltrio-verified-reviews-for-woocommerce' ) . '</strong> '
				. esc_html__( 'Nunca se premia una opinión buena ni se penaliza una mala.', 'veltrio-verified-reviews-for-woocommerce' ) . '</li>';
		} else {
			$html .= '<li>' . esc_html__( 'No damos nada a cambio de dejar una opinión.', 'veltrio-verified-reviews-for-woocommerce' ) . '</li>';
		}

		$html .= '<li>' . esc_html__( 'No publicamos opiniones inventadas ni compradas, y no borramos las malas: se responden.', 'veltrio-verified-reviews-for-woocommerce' ) . '</li>';
		$html .= '</ul>';

		$html .= '<p style="color:#555;font-size:14px;">'
			. esc_html__( 'Publicamos esta información en cumplimiento del artículo 20.4 del texto refundido de la Ley General para la Defensa de los Consumidores y Usuarios.', 'veltrio-verified-reviews-for-woocommerce' )
			. '</p>';

		$html .= '</div>';

		return $html;
	}
}