<?php
/**
 * La prueba de cada opinión: qué se compró, cuándo, y cuándo se opinó.
 *
 * POR QUÉ ESTO Y NO UN SELLO DE «CUMPLIMOS LA LEY»
 *
 * La primera idea fue poner un distintivo que dijera que la tienda cumple la normativa
 * española de reseñas. David lo cortó: «no quiero tener problemas con nadie». Y tenía razón
 * — un plugin que AFIRMA que una tienda cumple la ley está firmando algo que no controla, y
 * el día que algo falle el marrón es del comerciante y la reclamación viene aquí.
 *
 * Así que no se promete nada: SE DEMUESTRA. Debajo de cada reseña aparecen datos que este
 * plugin conoce con certeza absoluta, porque la opinión entró por un enlace firmado atado a
 * un pedido concreto:
 *
 *     ★★★★★  Compra verificada · pedido del 3 de agosto · opinión del 12 de agosto
 *
 * Ni una palabra sobre leyes. Solo hechos, y de los que hay respaldo.
 *
 * POR QUÉ ES UNA VENTAJA DE VERDAD
 *
 * «Compra verificada» lo pone cualquier plugin, y por eso ya no significa nada para quien
 * lee. Lo que ninguno enseña es CUÁNDO se compró y CUÁNDO se opinó — que es justo lo que
 * distingue una reseña real de una comprada. Y quien lo ve es el comprador, que es quien
 * decide.
 *
 * Aquí se puede hacer porque el enlace por pedido ya existía. Los que guardan las reseñas en
 * su propio servidor (Judge.me, Loox) enseñan lo que ellos deciden enseñar.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Prueba {

	/** Pedido del que salió la opinión. */
	const META_PEDIDO = '_vopi_pedido';

	/** Cuándo se hizo la compra (timestamp). */
	const META_COMPRA = '_vopi_comprado_en';

	/** Cuándo se dejó la opinión (timestamp). */
	const META_OPINION = '_vopi_opinado_en';

	/**
	 * De dónde salió la prueba. Ausente o 'enlace' = la recogió Opina por su enlace firmado.
	 * 'reconciliado' = opinión que ya existía, comprobada después contra un pedido real.
	 *
	 * 🔑 EXISTE PARA NO MENTIR EN LA HOJA DE RESPALDO. Las dos son compras verificadas de
	 * verdad, pero se acreditaron de forma distinta, y el día que alguien reclame hay que poder
	 * decir CÓMO se comprobó cada una. Enseñar «recogida por enlace único» sobre una opinión
	 * que se escribió en la ficha sería exactamente la clase de adorno que aquí no se pone.
	 */
	const META_ORIGEN = '_vopi_origen';

	public function __construct() {
		// Debajo del texto de la reseña, en la ficha del producto. Es el hook de WooCommerce
		// pensado para esto, así que respeta el tema de la tienda en vez de pelearse con él.
		add_action( 'woocommerce_review_meta', array( $this, 'pintar' ), 20 );
		// En la ficha, hacer que las estrellas del resumen (arriba, junto al precio) bajen a
		// las reseñas al pulsarlas. Por defecto WooCommerce solo lo hace con el texto de al
		// lado «(N valoraciones)», y casi nadie lo encuentra.
		add_action( 'wp_enqueue_scripts', array( $this, 'estrellas_a_resenas' ) );
	}

	/**
	 * Hace clicables las estrellas del resumen para bajar a las reseñas.
	 *
	 * Reutiliza el enlace que ya trae WooCommerce (el que abre la pestaña y baja), así que no
	 * pelea con el tema ni con la pestaña de reseñas: solo dispara lo que ya funciona.
	 */
	public function estrellas_a_resenas() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		wp_enqueue_script( 'vopi-estrellas', VOPI_URL . 'assets/estrellas.js', array(), VOPI_VERSION, true );
	}

	/**
	 * Los datos de una opinión, o null si no la generó este plugin.
	 *
	 * Devuelve null a propósito para las reseñas que ya estaban en la tienda antes de
	 * instalar el plugin: de esas no se sabe nada, y **enseñar una prueba de algo que no se
	 * ha comprobado sería exactamente lo contrario de lo que hace esto**.
	 *
	 * @param int $comment_id Comentario.
	 * @return array|null
	 */
	public static function de( $comment_id ) {
		$pedido = (int) get_comment_meta( $comment_id, self::META_PEDIDO, true );
		if ( $pedido <= 0 ) {
			return null;
		}
		return array(
			'pedido'  => $pedido,
			'compra'  => (int) get_comment_meta( $comment_id, self::META_COMPRA, true ),
			'opinion' => (int) get_comment_meta( $comment_id, self::META_OPINION, true ),
		);
	}

	/**
	 * Comprueba si una opinión que NO recogió Opina corresponde a una compra real, y si es
	 * así le añade la prueba reconstruida desde el pedido.
	 *
	 * Este es el motor de dos cosas: rescatar la opinión número uno de la tienda (escrita en
	 * la ficha, con compra real detrás) y el importador de opiniones que vengan de otro sitio.
	 * En los dos casos la regla es la misma:
	 *
	 *   - Si ya tiene prueba, NO se toca. Ni se pisa la de un enlace firmado ni se hace dos
	 *     veces.
	 *   - Se busca un pedido PAGADO con el MISMO correo que contenga el MISMO producto. Que
	 *     exista es la prueba —correo + producto + pedido cobrado—, y de paso da la fecha de
	 *     compra. No se pregunta a nadie ni se cree en ninguna etiqueta: se comprueba contra
	 *     los pedidos reales de la tienda.
	 *   - Si NO aparece ese pedido, se deja como está. NO se inventa una prueba: una opinión
	 *     sin compra que la respalde se queda sin sello, que es la verdad.
	 *
	 * No manda ningún correo ni avisa al cliente: solo escribe el dato por dentro.
	 *
	 * @param int $comment_id Comentario.
	 * @return int Id del pedido con el que se acreditó, o 0 si no se pudo (o ya tenía prueba).
	 */
	public static function reconciliar( $comment_id ) {
		// Ya tiene prueba (enlace de Opina o reconciliada antes): no se toca.
		if ( (int) get_comment_meta( $comment_id, self::META_PEDIDO, true ) > 0 ) {
			return 0;
		}

		$c = get_comment( $comment_id );
		if ( ! $c || empty( $c->comment_author_email ) || empty( $c->comment_post_ID ) ) {
			return 0;
		}
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}

		$pid   = (int) $c->comment_post_ID;
		$email = $c->comment_author_email;

		$pedidos = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'billing_email' => $email,
				'status'        => array( 'completed', 'processing' ),
				'limit'         => 50,
				'return'        => 'ids',
			)
		);

		$order_id = 0;
		$compra   = 0;
		foreach ( (array) $pedidos as $oid ) {
			$o = wc_get_order( $oid );
			// Un reembolso no acredita una compra: el sello del art. 20.4 se pondria sobre
			// una devolucion. Si no sabe decir su tipo, se acepta como hasta ahora.
			if ( ! $o || ( method_exists( $o, 'get_type' ) && 'shop_order' !== $o->get_type() ) ) {
				continue;
			}
			foreach ( $o->get_items() as $item ) {
				// Las líneas que no son producto (envío, cuota) no tienen product_id.
				if ( ! is_callable( array( $item, 'get_product_id' ) ) ) {
					continue;
				}
				if ( (int) $item->get_product_id() === $pid ) {
					$order_id = (int) $oid;
					$fecha    = $o->get_date_created();
					$compra   = $fecha ? (int) $fecha->getTimestamp() : 0;
					break 2;
				}
			}
		}

		if ( $order_id <= 0 ) {
			// No consta esa compra en la tienda: se deja sin sello. No se inventa nada.
			return 0;
		}

		$opinion = ! empty( $c->comment_date ) ? (int) strtotime( $c->comment_date ) : 0;

		add_comment_meta( $comment_id, self::META_PEDIDO, $order_id, true );
		add_comment_meta( $comment_id, self::META_COMPRA, $compra, true );
		add_comment_meta( $comment_id, self::META_OPINION, $opinion, true );
		add_comment_meta( $comment_id, self::META_ORIGEN, 'reconciliado', true );

		return $order_id;
	}

	/**
	 * Pinta la línea de la prueba debajo de la reseña.
	 */
	public function pintar() {
		$comentario = get_comment();
		if ( ! $comentario ) {
			return;
		}
		$p = self::de( $comentario->comment_ID );
		if ( null === $p ) {
			return;
		}

		$formato = get_option( 'date_format' );
		$partes  = array();

		// El número de pedido NO se enseña: es un dato del cliente y no aporta nada a quien
		// lee. Lo que importa es la fecha, que es lo que sitúa la opinión en el tiempo.
		if ( $p['compra'] > 0 ) {
			/* translators: %s: fecha de la compra. */
			$partes[] = sprintf( __( 'pedido del %s', 'veltrio-verified-reviews-for-woocommerce' ), date_i18n( $formato, $p['compra'] ) );
		}
		if ( $p['opinion'] > 0 ) {
			/* translators: %s: fecha de la opinión. */
			$partes[] = sprintf( __( 'opinión del %s', 'veltrio-verified-reviews-for-woocommerce' ), date_i18n( $formato, $p['opinion'] ) );
		}
		if ( empty( $partes ) ) {
			return;
		}

		printf(
			'<p class="vopi-prueba" style="margin:4px 0 0;font-size:12px;color:#646970;">'
			. '<span aria-hidden="true">&#10003;</span> <strong>%s</strong> · %s</p>',
			esc_html__( 'Compra verificada', 'veltrio-verified-reviews-for-woocommerce' ),
			esc_html( implode( ' · ', $partes ) )
		);
	}

	/**
	 * El respaldo de una opinión, para cuando al comerciante le reclamen.
	 *
	 * No promete nada ni certifica nada: enseña lo que hay guardado. Si mañana alguien
	 * discute una reseña, el comerciante puede decir de qué pedido salió y en qué fechas,
	 * en lugar de encogerse de hombros.
	 *
	 * @param int $comment_id Comentario.
	 * @return array Filas «etiqueta => valor» listas para enseñar.
	 */
	public static function respaldo( $comment_id ) {
		$p = self::de( $comment_id );
		if ( null === $p ) {
			return array(
				__( 'Origen', 'veltrio-verified-reviews-for-woocommerce' ) =>
					__( 'Esta opinión no la recogió Veltrio Verified Reviews: no hay respaldo que enseñar.', 'veltrio-verified-reviews-for-woocommerce' ),
			);
		}

		$c       = get_comment( $comment_id );
		$formato = get_option( 'date_format' ) . ' H:i';

		// La verdad sobre CÓMO se acreditó, que no es igual en las dos. No se dice «enlace
		// único» sobre una opinión que se escribió en la ficha y se comprobó después.
		$origen = get_comment_meta( $comment_id, self::META_ORIGEN, true );
		$como   = ( 'reconciliado' === $origen )
			? __( 'Opinión ya existente en la tienda, verificada contra un pedido pagado de WooCommerce con el mismo correo y el mismo producto.', 'veltrio-verified-reviews-for-woocommerce' )
			: __( 'Enlace único enviado por correo a la dirección del pedido, válido para ese pedido y revocado al usarse.', 'veltrio-verified-reviews-for-woocommerce' );

		$filas   = array(
			__( 'Pedido', 'veltrio-verified-reviews-for-woocommerce' )          => '#' . $p['pedido'],
			__( 'Fecha de la compra', 'veltrio-verified-reviews-for-woocommerce' ) => $p['compra'] ? date_i18n( $formato, $p['compra'] ) : '—',
			__( 'Fecha de la opinión', 'veltrio-verified-reviews-for-woocommerce' ) => $p['opinion'] ? date_i18n( $formato, $p['opinion'] ) : '—',
			__( 'Cómo se recogió', 'veltrio-verified-reviews-for-woocommerce' ) => $como,
		);

		if ( $c ) {
			$filas[ __( 'Valoración', 'veltrio-verified-reviews-for-woocommerce' ) ] = get_comment_meta( $comment_id, 'rating', true ) . ' / 5';
			$filas[ __( 'Correo del cliente', 'veltrio-verified-reviews-for-woocommerce' ) ] = $c->comment_author_email;
			$filas[ __( 'Estado', 'veltrio-verified-reviews-for-woocommerce' ) ] = ( '1' === $c->comment_approved )
				? __( 'Publicada', 'veltrio-verified-reviews-for-woocommerce' )
				: __( 'Pendiente de aprobación', 'veltrio-verified-reviews-for-woocommerce' );
		}

		// Los días que pasaron entre comprar y opinar. Es el dato que de verdad distingue una
		// reseña real de una fabricada, y el que mira quien reclama.
		if ( $p['compra'] > 0 && $p['opinion'] > 0 ) {
			$dias = (int) floor( ( $p['opinion'] - $p['compra'] ) / DAY_IN_SECONDS );
			$filas[ __( 'Días entre la compra y la opinión', 'veltrio-verified-reviews-for-woocommerce' ) ] = $dias;
		}

		return $filas;
	}
}
