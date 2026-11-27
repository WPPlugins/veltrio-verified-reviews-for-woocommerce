<?php
/**
 * Token seguro por pedido para la página de opinión (sin login).
 *
 * El token es un pase al portador: quien tenga el enlace del correo entra. Por
 * eso caduca y se revoca en cuanto se usa. Antes no hacía ninguna de las dos
 * cosas, así que el enlace seguía abriendo años después una página con el
 * nombre del cliente y la lista de lo que había comprado.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/nucleo/VentanaLegal.php';

class VOPI_Tokens {

	const META    = '_veltrio_reviews_token';
	const META_AT = '_veltrio_reviews_token_at';

	/**
	 * Días que vale un enlace de opinión desde que se emite.
	 *
	 * @return int
	 */
	/**
	 * Días de la VENTANA LEGAL: cuánto tiempo después de comprar cabe una reseña.
	 *
	 * LA NORMA. Art. 20 TRLGDCU, redacción dada por la Ley 10/2025, de 26 de diciembre
	 * (en vigor desde el 28-dic-2025), verificado en el texto consolidado del BOE:
	 *
	 *   «las reseñas emitidas deberán referirse a productos o servicios adquiridos o
	 *    utilizados en los TREINTA DÍAS NATURALES ANTERIORES a la fecha de la reseña»
	 *
	 * Es distinto de `dias_validez()`, que es cuánto dura el ENLACE desde que se emite.
	 * Aquí se cuenta desde la COMPRA, que es lo que dice la ley. Antes solo existía lo
	 * primero: con 7 días de espera y 90 de enlace, un cliente podía opinar tres meses
	 * después de comprar.
	 *
	 * SE PUEDE AJUSTAR, y a propósito:
	 *
	 *  - La norma es española. Una tienda que venda fuera puede tener otro criterio.
	 *  - El periodo transitorio de doce meses de esa ley habla de «adaptar sus servicios
	 *    de atención a la clientela», y NO está cerrado si cubre también esta reforma del
	 *    art. 20. Mientras eso no se aclare, esto no puede ser un muro.
	 *
	 * Con 0 se desactiva. Nunca por defecto.
	 *
	 * @return int
	 */
	public static function dias_ventana_legal() {
		return (int) apply_filters( 'vopi_dias_ventana_legal', 30 );
	}

	/**
	 * ¿Esta compra sigue dentro de la ventana en la que la ley admite una reseña?
	 *
	 * Si no se puede saber cuándo compró, se deja pasar: el fallo sería nuestro y no del
	 * cliente, y cerrarle la puerta por un dato que nos falta a nosotros es lo peor que
	 * se puede hacer con alguien que venía a ayudar.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	public static function dentro_de_ventana( $order ) {
		// La decision vive en el nucleo, que es PHP puro y recibe el momento actual en vez de
		// preguntarlo: una decision que llama a `time()` por su cuenta solo se puede probar hoy.
		// Aqui se queda lo unico que es de WooCommerce: sacarle la fecha al pedido.
		$ts = 0;
		if ( $order && is_callable( array( $order, 'get_date_created' ) ) ) {
			$creado = $order->get_date_created();
			$ts     = $creado ? (int) $creado->getTimestamp() : 0;
		}

		return \Veltrio\Opina\Nucleo\VentanaLegal::dentro( self::dias_ventana_legal(), $ts, time() );
	}

	public static function dias_validez() {
		return (int) apply_filters( 'vopi_token_dias_validez', 90 );
	}

	/**
	 * Obtener (o crear) el token de un pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string
	 */
	public static function ensure( $order ) {
		$token = $order->get_meta( self::META );
		if ( ! $token ) {
			$token = wp_generate_password( 24, false, false );
			$order->update_meta_data( self::META, $token );
			$order->update_meta_data( self::META_AT, time() );
			$order->save();
		}
		return $token;
	}

	/**
	 * Revocar el token: el enlace deja de servir.
	 *
	 * @param WC_Order $order Pedido.
	 */
	public static function revoke( $order ) {
		$order->delete_meta_data( self::META );
		$order->delete_meta_data( self::META_AT );
		$order->save();
	}

	/**
	 * URL de la página de opinión de un pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string
	 */
	public static function url( $order, $pre = 0 ) {
		$token = self::ensure( $order );
		$args  = array(
			'vopi_review' => $order->get_id(),
			't'           => $token,
		);

		// `pre` es la nota que el cliente ha pulsado EN EL CORREO. Llega solo como punto
		// de partida: la pagina la marca, pero el cliente puede cambiarla antes de enviar,
		// y no se guarda nada hasta que envia el formulario. Sin esto, quien pulsa una
		// estrella en el correo aterriza en un formulario vacio y tiene que volver a
		// elegir: es justo donde se pierde la mitad de la gente.
		$pre = (int) $pre;
		if ( $pre >= 1 && $pre <= 5 ) {
			$args['pre'] = $pre;
		}

		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * URL de la página cuando ya no hay token (por ejemplo, tras opinar).
	 *
	 * @param int $order_id Pedido.
	 * @return string
	 */
	public static function url_sin_token( $order_id ) {
		return add_query_arg( array( 'vopi_review' => absint( $order_id ) ), home_url( '/' ) );
	}

	/**
	 * Cuándo se emitió el token.
	 *
	 * Los pedidos que ya tenían token antes de esta versión no guardan la fecha.
	 * Para no dejar tirados a esos clientes se usa, por este orden: la fecha del
	 * token, la del envío del correo y la de creación del pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return int Marca de tiempo, o 0 si no hay forma de saberlo.
	 */
	protected static function emitido_en( $order ) {
		$at = (int) $order->get_meta( self::META_AT );
		if ( $at > 0 ) {
			return $at;
		}

		$enviado = (int) $order->get_meta( '_veltrio_reviews_sent_at' );
		if ( $enviado > 0 ) {
			return $enviado;
		}

		if ( is_callable( array( $order, 'get_date_created' ) ) ) {
			$creado = $order->get_date_created();
			if ( $creado ) {
				return (int) $creado->getTimestamp();
			}
		}

		return 0;
	}

	/**
	 * Por qué un token no sirve (o que sí sirve).
	 *
	 * @param mixed  $order_id         ID del pedido.
	 * @param string $token            Token recibido.
	 * @param bool   $omitir_caducidad Para comprobar solo la coincidencia.
	 * @return string ok | caducado | no_valido
	 */
	public static function motivo( $order_id, $token, $omitir_caducidad = false ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return 'no_valido';
		}

		$stored = $order->get_meta( self::META );
		if ( ! $stored || ! is_string( $token ) || ! hash_equals( (string) $stored, $token ) ) {
			return 'no_valido';
		}

		if ( $omitir_caducidad ) {
			return 'ok';
		}

		$emitido = self::emitido_en( $order );
		if ( $emitido > 0 && ( time() - $emitido ) > ( self::dias_validez() * DAY_IN_SECONDS ) ) {
			return 'caducado';
		}

		// LA VENTANA LEGAL, que manda sobre la validez del enlace.
		//
		// El enlace dura 90 dias desde que se emite; la ley pide que la resena se refiera a
		// una compra de los 30 dias anteriores. Con solo lo primero, un cliente con 7 dias
		// de espera podia opinar el dia 96 desde su compra: fuera de plazo.
		//
		// Se comprueba aqui, en el mismo sitio que la caducidad, para que no haya forma de
		// entrar por otra puerta: `validate()` pasa por aqui, y la pagina de valoracion
		// pasa por `validate()`.
		if ( ! self::dentro_de_ventana( $order ) ) {
			return 'fuera_de_plazo';
		}

		return 'ok';
	}

	/**
	 * Validar un token y devolver el pedido si es correcto y está vigente.
	 *
	 * @param mixed  $order_id ID del pedido.
	 * @param string $token    Token recibido.
	 * @return WC_Order|false
	 */
	public static function validate( $order_id, $token ) {
		if ( 'ok' !== self::motivo( $order_id, $token ) ) {
			return false;
		}
		return wc_get_order( absint( $order_id ) );
	}
}
