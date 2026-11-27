<?php
/**
 * Construcción y envío del email de solicitud de opinión.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Mailer {

	/**
	 * Productos únicos de un pedido, con su enlace a la sección de valoraciones.
	 *
	 * @param WC_Order $order Pedido.
	 * @return array Lista de array( 'name' => ..., 'link' => ... ).
	 */
	protected static function order_products( $order ) {
		$items = array();
		if ( ! $order ) {
			return $items;
		}
		foreach ( $order->get_items() as $item ) {
			if ( ! is_callable( array( $item, 'get_product' ) ) ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			// Producto excluido (plan de mantenimiento, suscripción…): fuera del correo y de
			// la página de opinión. Ver VOPI_Exclusion.
			if ( class_exists( 'VOPI_Exclusion' ) && VOPI_Exclusion::excluido( $product_id ) ) {
				continue;
			}
			if ( isset( $items[ $product_id ] ) ) {
				continue;
			}
			$link = get_permalink( $product_id );
			if ( ! $link ) {
				continue;
			}
			$items[ $product_id ] = array(
				// El id hace falta para sacar la foto en el correo. Sin el, el bloque de
				// productos se pintaba sin imagenes y no fallaba nada: simplemente no salian.
				'id'   => $product_id,
				'name' => $product->get_name(),
				'link' => $link . '#reviews',
			);
		}
		return array_values( $items );
	}

	/**
	 * Enlace de opinión resuelto según el modo.
	 *
	 * @param WC_Order|null $order    Pedido (o null para pruebas).
	 * @param array         $settings Ajustes.
	 * @return string
	 */
	public static function get_review_link( $order, $settings ) {
		if ( isset( $settings['review_mode'] ) && 'custom' === $settings['review_mode'] ) {
			return isset( $settings['review_url'] ) ? $settings['review_url'] : '';
		}

		// Modo producto: página de opinión propia del plugin (token seguro, sin login).
		if ( $order && class_exists( 'VOPI_Tokens' ) ) {
			return VOPI_Tokens::url( $order );
		}
		return '';
	}

	/**
	 * Bloque HTML con la lista de productos a valorar (solo si hay más de uno).
	 *
	 * @param WC_Order $order Pedido.
	 * @return string
	 */
	protected static function products_html( $order ) {
		$products = self::order_products( $order );
		if ( count( $products ) < 2 ) {
			return '';
		}

		// CON SU FOTO, NO UNA LISTA DE ENLACES. 13-ago-2026.
		//
		// Antes esto era un `<ul>` de enlaces azules. El cliente abre el correo dias
		// despues de comprar y lo primero que necesita es RECONOCER lo que compro; un
		// nombre de producto en texto no se lo recuerda, la foto si.
		//
		// Se usa tabla y estilos en linea porque esto es un correo: Outlook no entiende
		// flexbox ni hojas de estilo. Y la imagen lleva `alt` con el nombre, porque muchos
		// clientes de correo bloquean imagenes de serie y ahi es donde se lee el texto.
		$html  = '<p style="margin:26px 0 10px;font-weight:bold;font-size:15px;">';
		$html .= esc_html__( 'Lo que compró:', 'veltrio-verified-reviews-for-woocommerce' );
		$html .= '</p><table role="presentation" cellpadding="0" cellspacing="0" width="100%">';

		foreach ( $products as $p ) {
			$img = '';
			if ( ! empty( $p['id'] ) ) {
				$producto = function_exists( 'wc_get_product' ) ? wc_get_product( $p['id'] ) : null;
				if ( $producto ) {
					$src = wp_get_attachment_image_url( $producto->get_image_id(), 'thumbnail' );
					if ( $src ) {
						$img = '<img src="' . esc_url( $src ) . '" width="56" height="56" alt="' .
							esc_attr( $p['name'] ) . '" style="display:block;border-radius:8px;object-fit:cover;">';
					}
				}
			}

			$html .= '<tr>';
			$html .= '<td width="70" valign="top" style="padding:6px 12px 6px 0;">' . $img . '</td>';
			$html .= '<td valign="middle" style="padding:6px 0;font-size:14px;line-height:1.5;">';
			$html .= '<a href="' . esc_url( $p['link'] ) . '" style="color:#2b2b33;text-decoration:none;">' .
				esc_html( $p['name'] ) . '</a>';
			$html .= '</td></tr>';
		}

		$html .= '</table>';
		return $html;
	}

	/**
	 * Las cinco estrellas del correo, cada una con su enlace.
	 *
	 * ESTO ES LO QUE HACE QUE LA GENTE OPINE. Un correo con un boton «deja tu opinion»
	 * pide dos decisiones: abrir la pagina y, ya alli, elegir la nota. Con las estrellas
	 * dentro del correo, el cliente decide UNA vez —pulsa la que piensa— y aterriza con
	 * esa nota ya marcada, listo para enviar.
	 *
	 * La nota que viaja en el enlace es solo un punto de partida: en la pagina se puede
	 * cambiar, y no se guarda nada hasta que el cliente envia el formulario. Aqui no se
	 * esta registrando ninguna valoracion.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string
	 */
	protected static function estrellas_html( $order ) {
		if ( ! $order || ! class_exists( 'VOPI_Tokens' ) ) {
			return '';
		}

		$html  = '<p style="margin:0 0 10px;font-size:16px;font-weight:600;color:#2b2b33;">';
		$html .= esc_html__( '¿Qué tal ha ido?', 'veltrio-verified-reviews-for-woocommerce' );
		$html .= '</p>';
		// `align=center` y `margin:0 auto`: una tabla no se centra con text-align, y en
		// correo hay que decirlo de las dos formas para que Outlook tambien lo respete.
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto;"><tr>';

		for ( $i = 1; $i <= 5; $i++ ) {
			/* translators: %d: número de estrellas. */
			$titulo = sprintf( _n( '%d estrella', '%d estrellas', $i, 'veltrio-verified-reviews-for-woocommerce' ), $i );
			$html  .= '<td style="padding:0 3px;">';
			$html  .= '<a href="' . esc_url( VOPI_Tokens::url( $order, $i ) ) . '" target="_blank" rel="noopener" ' .
				'title="' . esc_attr( $titulo ) . '" ' .
				'style="text-decoration:none;font-size:34px;line-height:1;color:#e6a817;">&#9733;</a>';
			$html  .= '</td>';
		}

		$html .= '</tr></table>';
		return $html;
	}

	/**
	 * Sustituir variables de texto de un pedido.
	 *
	 * @param string        $text     Texto.
	 * @param WC_Order|null $order    Pedido.
	 * @param array         $settings Ajustes.
	 * @return string
	 */
	protected static function replace_vars( $text, $order, $settings ) {
		$name = $order ? trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) : '';
		if ( '' === $name ) {
			$name = __( 'cliente', 'veltrio-verified-reviews-for-woocommerce' );
		}
		$pairs = array(
			'{customer_name}' => $name,
			'{order_id}'      => $order ? $order->get_order_number() : '',
			'{shop_name}'     => get_bloginfo( 'name' ),
		);
		return strtr( $text, $pairs );
	}

	/**
	 * Asunto con variables sustituidas.
	 */
	public static function build_subject( $order, $settings ) {
		return wp_strip_all_tags( self::replace_vars( $settings['subject'], $order, $settings ) );
	}

	/**
	 * Construir el cuerpo HTML (texto escapado + enlace controlado + botón + lista).
	 *
	 * @param string $body_raw   Texto del cuerpo (plano).
	 * @param string $review_link Enlace resuelto.
	 * @param array  $settings    Ajustes.
	 * @param string $products_html Bloque de productos (puede ir vacío).
	 * @param WC_Order|null $order  Pedido (para {customer_name} etc.).
	 * @return string
	 */
	protected static function render( $body_raw, $review_link, $settings, $products_html, $order, $stars_html = '' ) {
		$body = self::replace_vars( $body_raw, $order, $settings );
		$body_html = nl2br( esc_html( $body ) );

		// Si el cuerpo ya incluye el enlace en texto, no añadimos también el botón (evita duplicar).
		$has_inline = ( false !== strpos( (string) $body_raw, '{review_link}' ) );

		$link_html = $review_link
			? '<a href="' . esc_url( $review_link ) . '" style="color:#7c5cfc;word-break:break-all;">' . esc_html( $review_link ) . '</a>'
			: '';
		$body_html = str_replace( '{review_link}', $link_html, $body_html );

		$data = array(
			'shop_name'     => get_bloginfo( 'name' ),
			'body_html'     => $body_html,
			'button_text'   => isset( $settings['button_text'] ) ? $settings['button_text'] : __( 'Dejar una opinión', 'veltrio-verified-reviews-for-woocommerce' ),
			'button_color'  => isset( $settings['button_color'] ) ? $settings['button_color'] : '#7c5cfc',
			'review_link'   => $review_link,
			'show_button'   => ( $review_link && ! $has_inline ),
			'products_html' => $products_html,
			'stars_html'    => $stars_html,
		);

		ob_start();
		$template = VOPI_PATH . 'templates/email-review-request.php';
		if ( file_exists( $template ) ) {
			include $template;
		}
		return ob_get_clean();
	}

	/**
	 * Cabeceras (HTML + remitente WooCommerce si está configurado).
	 */
	protected static function headers() {
		$headers    = array( 'Content-Type: text/html; charset=UTF-8' );
		$from_name  = get_option( 'woocommerce_email_from_name' );
		$from_email = get_option( 'woocommerce_email_from_address' );
		if ( $from_email && is_email( $from_email ) ) {
			$name      = $from_name ? $from_name : get_bloginfo( 'name' );
			$headers[] = 'From: ' . $name . ' <' . $from_email . '>';
		}
		return $headers;
	}

	/**
	 * Enviar la solicitud de opinión de un pedido real.
	 *
	 * @return bool
	 */
	public static function send( $order, $settings ) {
		$to = $order->get_billing_email();
		if ( ! $to || ! is_email( $to ) ) {
			return false;
		}
		$review_link = self::get_review_link( $order, $settings );

		// Las estrellas van ANTES que los productos: es la accion que se le pide al
		// cliente, y lo que se pide va arriba. La lista de lo que compro es contexto.
		$subject = self::build_subject( $order, $settings );
		$html    = self::render(
			$settings['body'],
			$review_link,
			$settings,
			self::products_html( $order ),
			$order,
			self::estrellas_html( $order )
		);

		return (bool) wp_mail( $to, $subject, $html, self::headers() );
	}

	/**
	 * Enviar un email de prueba (con datos y, en modo producto, un producto de ejemplo).
	 *
	 * @return bool
	 */
	public static function send_test( $to, $settings ) {
		if ( ! $to || ! is_email( $to ) ) {
			return false;
		}

		$mode        = isset( $settings['review_mode'] ) ? $settings['review_mode'] : 'product';
		$review_link = ( 'custom' === $mode && isset( $settings['review_url'] ) ) ? $settings['review_url'] : '';

		$subject = wp_strip_all_tags(
			strtr( $settings['subject'], array( '{shop_name}' => get_bloginfo( 'name' ), '{order_id}' => '12345', '{customer_name}' => 'Ana' ) )
		);
		$body = strtr( $settings['body'], array( '{customer_name}' => 'Ana', '{order_id}' => '12345', '{shop_name}' => get_bloginfo( 'name' ) ) );
		$body_html = nl2br( esc_html( $body ) );
		$link_html = $review_link
			? '<a href="' . esc_url( $review_link ) . '" style="color:#7c5cfc;word-break:break-all;">' . esc_html( $review_link ) . '</a>'
			: '<em>' . esc_html__( '(en un pedido real, aquí irá tu página de opinión con estrellas)', 'veltrio-verified-reviews-for-woocommerce' ) . '</em>';
		$has_inline = ( false !== strpos( (string) $settings['body'], '{review_link}' ) );
		$body_html  = str_replace( '{review_link}', $link_html, $body_html );

		$data = array(
			'shop_name'     => get_bloginfo( 'name' ),
			'body_html'     => $body_html,
			'button_text'   => isset( $settings['button_text'] ) ? $settings['button_text'] : __( 'Dejar una opinión', 'veltrio-verified-reviews-for-woocommerce' ),
			'button_color'  => isset( $settings['button_color'] ) ? $settings['button_color'] : '#7c5cfc',
			'review_link'   => $review_link,
			'show_button'   => ( $review_link && ! $has_inline ),
			'products_html' => '',
		);

		ob_start();
		$template = VOPI_PATH . 'templates/email-review-request.php';
		if ( file_exists( $template ) ) {
			include $template;
		}
		$html = ob_get_clean();

		return (bool) wp_mail( $to, '[Prueba] ' . $subject, $html, self::headers() );
	}
}
