<?php
/**
 * Pestaña «Pendientes»: moderar desde el propio plugin.
 *
 * POR QUE EXISTE (13-ago-2026)
 *
 * El plugin pide las opiniones y luego desaparece: las que llegan van a parar a
 * «Productos → Valoraciones», una pantalla de WooCommerce que muchos comerciantes no
 * saben que existe. El caso real: llegaron dos opiniones de cinco estrellas y estuvieron
 * horas sin publicar porque nadie sabia donde mirar.
 *
 * Una opinion sin aprobar no la ve nadie. Y como el plugin no avisaba de que habia algo
 * esperando, el trabajo de pedirlas se perdia justo en el ultimo paso.
 *
 * Aqui se listan, se aprueban y se rechazan sin salir del plugin, y el numero de
 * pendientes se ve en la propia pestaña.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Pendientes {

	/** Permiso necesario. Es el de WordPress para moderar, no uno propio. */
	const CAP = 'moderate_comments';

	/** Cuantas se listan por pantalla. */
	const POR_PAGINA = 20;

	public function __construct() {
		add_action( 'admin_post_vopi_moderar', array( $this, 'procesar_accion' ) );
	}

	/**
	 * Cuantas opiniones hay esperando aprobacion.
	 *
	 * Se usa para el numero de la pestaña. Cuenta SOLO valoraciones de producto: los
	 * comentarios del blog no son cosa de este plugin.
	 *
	 * @return int
	 */
	public static function cuantas_pendientes() {
		$n = get_comments(
			array(
				'status'   => 'hold',
				'type'     => 'review',
				'count'    => true,
				'post_type' => 'product',
			)
		);
		return (int) $n;
	}

	/**
	 * Las opiniones pendientes, con lo necesario para pintarlas.
	 *
	 * @param int $pagina Pagina, empezando en 1.
	 * @return array
	 */
	public static function pendientes( $pagina = 1 ) {
		$pagina = max( 1, (int) $pagina );

		return get_comments(
			array(
				'status'    => 'hold',
				'type'      => 'review',
				'post_type' => 'product',
				'number'    => self::POR_PAGINA,
				'offset'    => ( $pagina - 1 ) * self::POR_PAGINA,
				'orderby'   => 'comment_date_gmt',
				'order'     => 'DESC',
			)
		);
	}

	/**
	 * Aprobar o rechazar. Llega por `admin-post.php`, con nonce.
	 *
	 * Se comprueban las tres cosas por separado —permiso, nonce y que lo que se modera sea
	 * de verdad una valoracion— porque son fallos distintos: no es lo mismo un enlace
	 * caducado que alguien intentando moderar sin permiso.
	 */
	public function procesar_accion() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'No tienes permiso para moderar opiniones.', 'veltrio-verified-reviews-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$id  = isset( $_POST['comment_id'] ) ? absint( wp_unslash( $_POST['comment_id'] ) ) : 0;
		$que = isset( $_POST['que'] ) ? sanitize_key( wp_unslash( $_POST['que'] ) ) : '';

		check_admin_referer( 'vopi_moderar_' . $id );

		$comentario = $id ? get_comment( $id ) : null;
		if ( ! $comentario ) {
			$this->volver( 'no_existe' );
		}

		// Que sea una valoracion de producto y no otra cosa: este boton no puede servir
		// para moderar los comentarios del blog por la puerta de atras.
		$post = get_post( $comentario->comment_post_ID );
		if ( ! $post || 'product' !== $post->post_type ) {
			$this->volver( 'no_es_opinion' );
		}

		if ( 'aprobar' === $que ) {
			wp_set_comment_status( $id, 'approve' );
			$this->volver( 'aprobada' );
		}

		if ( 'rechazar' === $que ) {
			// A la papelera, NO borrado: una opinion rechazada por error se recupera.
			wp_trash_comment( $id );
			$this->volver( 'rechazada' );
		}

		$this->volver( 'nada' );
	}

	/**
	 * Volver a la pestaña con el aviso puesto.
	 *
	 * @param string $aviso Clave del aviso.
	 */
	protected function volver( $aviso ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => VOPI_Settings::PAGE_SLUG,
					'tab'         => 'pendientes',
					'vopi_notice' => $aviso,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Resumen de las valoraciones de la tienda.
	 *
	 * El comerciante quiere ver de un vistazo lo que tiene, no solo lo que le falta por
	 * moderar. Son las tres cifras que importan: cuántas hay publicadas, qué nota media
	 * tienen y cuántas están esperando.
	 *
	 * @return array{publicadas:int,media:float,pendientes:int}
	 */
	public static function resumen() {
		$aprobadas = get_comments(
			array(
				'status'    => 'approve',
				'type'      => 'review',
				'post_type' => 'product',
				'number'    => 500,
			)
		);

		$suma = 0;
		$con_nota = 0;
		foreach ( $aprobadas as $c ) {
			$r = (int) get_comment_meta( $c->comment_ID, 'rating', true );
			if ( $r > 0 ) {
				$suma += $r;
				$con_nota++;
			}
		}

		return array(
			'publicadas' => count( $aprobadas ),
			// Sin ninguna nota la media NO es cero: es que no hay media. Un 0,0 en grande
			// diría que la tienda está valorada con un cero, que es justo lo contrario.
			'media'      => $con_nota > 0 ? round( $suma / $con_nota, 2 ) : 0.0,
			'con_nota'   => $con_nota,
			'pendientes' => self::cuantas_pendientes(),
		);
	}

	/**
	 * Las estrellas, en grande y legibles, con su texto para quien no las vea.
	 *
	 * @param float $nota   Nota de 0 a 5.
	 * @param int   $tamano Tamaño en píxeles.
	 * @return string
	 */
	public static function estrellas( $nota, $tamano = 18 ) {
		$llenas = (int) floor( $nota );
		$media  = ( $nota - $llenas ) >= 0.5;
		$html   = '<span aria-hidden="true" style="color:#e6a817;font-size:' . (int) $tamano . 'px;letter-spacing:2px;white-space:nowrap;">';
		for ( $i = 1; $i <= 5; $i++ ) {
			if ( $i <= $llenas ) {
				$html .= '★';
			} elseif ( $i === $llenas + 1 && $media ) {
				$html .= '⯨';
			} else {
				$html .= '☆';
			}
		}
		$html .= '</span> <span class="screen-reader-text">';
		$html .= esc_html( sprintf( /* translators: %s: nota. */ __( '%s de 5', 'veltrio-verified-reviews-for-woocommerce' ), number_format_i18n( $nota, 1 ) ) );
		$html .= '</span>';
		return $html;
	}

	/**
	 * La franja de resumen que va sobre las dos pestañas.
	 */
	public static function render_resumen() {
		$r = self::resumen();

		$caja = 'flex:1 1 180px;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:18px 20px;';
		$cifra = 'font:700 30px/1.1 -apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1d2327;margin:6px 0 2px;';
		$rotulo = 'color:#646970;font-size:13px;text-transform:uppercase;letter-spacing:.4px;';

		echo '<div style="display:flex;gap:14px;flex-wrap:wrap;margin:18px 0 4px;">';

		echo '<div style="' . esc_attr( $caja ) . '">';
		echo '<div style="' . esc_attr( $rotulo ) . '">' . esc_html__( 'Nota media', 'veltrio-verified-reviews-for-woocommerce' ) . '</div>';
		if ( $r['con_nota'] > 0 ) {
			echo '<div style="' . esc_attr( $cifra ) . '">' . esc_html( number_format_i18n( $r['media'], 2 ) ) . '</div>';
			echo self::estrellas( $r['media'], 22 ); // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo '<div style="' . esc_attr( $cifra ) . 'color:#646970;">—</div>';
			echo '<span style="color:#646970;font-size:13px;">' . esc_html__( 'Todavía sin valoraciones', 'veltrio-verified-reviews-for-woocommerce' ) . '</span>';
		}
		echo '</div>';

		echo '<div style="' . esc_attr( $caja ) . '">';
		echo '<div style="' . esc_attr( $rotulo ) . '">' . esc_html__( 'Publicadas', 'veltrio-verified-reviews-for-woocommerce' ) . '</div>';
		echo '<div style="' . esc_attr( $cifra ) . '">' . esc_html( number_format_i18n( $r['publicadas'] ) ) . '</div>';
		echo '<span style="color:#646970;font-size:13px;">' . esc_html__( 'visibles en las fichas', 'veltrio-verified-reviews-for-woocommerce' ) . '</span>';
		echo '</div>';

		echo '<div style="' . esc_attr( $caja );
		if ( $r['pendientes'] > 0 ) {
			echo 'border-color:#dba617;background:#fcf9e8;';
		}
		echo '">';
		echo '<div style="' . esc_attr( $rotulo ) . '">' . esc_html__( 'Esperando aprobación', 'veltrio-verified-reviews-for-woocommerce' ) . '</div>';
		echo '<div style="' . esc_attr( $cifra ) . '">' . esc_html( number_format_i18n( $r['pendientes'] ) ) . '</div>';
		echo '<span style="color:#646970;font-size:13px;">';
		echo $r['pendientes'] > 0
			? esc_html__( 'nadie las ve hasta que las apruebes', 'veltrio-verified-reviews-for-woocommerce' )
			: esc_html__( 'nada pendiente', 'veltrio-verified-reviews-for-woocommerce' );
		echo '</span></div>';

		echo '</div>';
	}

	/**
	 * Pestaña con las opiniones YA publicadas.
	 */
	public static function render_publicadas() {
		$lista = get_comments(
			array(
				'status'    => 'approve',
				'type'      => 'review',
				'post_type' => 'product',
				'number'    => 50,
				'orderby'   => 'comment_date_gmt',
				'order'     => 'DESC',
			)
		);

		if ( empty( $lista ) ) {
			echo '<div style="padding:28px;text-align:center;background:#fff;border:1px solid #dcdcde;border-radius:8px;margin-top:16px;">';
			echo '<p style="font-size:15px;margin:0 0 6px;"><strong>' . esc_html__( 'Todavía no hay ninguna opinión publicada.', 'veltrio-verified-reviews-for-woocommerce' ) . '</strong></p>';
			echo '<p style="margin:0;color:#666;">' . esc_html__( 'En cuanto apruebes la primera, aparecerá aquí y en la ficha del producto.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped" style="margin-top:14px;"><thead><tr>';
		echo '<th style="width:130px;">' . esc_html__( 'Fecha', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:170px;">' . esc_html__( 'Cliente', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:210px;">' . esc_html__( 'Producto', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:130px;">' . esc_html__( 'Nota', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Opinión', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $lista as $c ) {
			$rating = (int) get_comment_meta( $c->comment_ID, 'rating', true );
			echo '<tr>';
			echo '<td>' . esc_html( mysql2date( 'j M Y H:i', $c->comment_date ) ) . '</td>';
			echo '<td><strong>' . esc_html( $c->comment_author ) . '</strong></td>';
			echo '<td><a href="' . esc_url( (string) get_permalink( $c->comment_post_ID ) ) . '" target="_blank" rel="noopener">' .
				esc_html( (string) get_the_title( $c->comment_post_ID ) ) . '</a></td>';
			echo '<td>' . self::estrellas( $rating, 17 ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( wp_strip_all_tags( $c->comment_content ) );
			echo self::respaldo( (int) $c->comment_ID ); // phpcs:ignore WordPress.Security.EscapeOutput
			// La respuesta de la tienda: caja para escribirla (Pro) o el gancho al Pro.
			if ( class_exists( 'VOPI_Respuesta' ) ) {
				echo VOPI_Respuesta::caja( (int) $c->comment_ID ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * El respaldo de una opinión, plegado debajo de ella.
	 *
	 * PARA QUÉ SIRVE ESTO DE VERDAD: el día que alguien discuta una reseña —un competidor,
	 * un cliente enfadado, una reclamación de consumo— el comerciante puede abrir esto y
	 * decir de qué pedido salió y en qué fechas, en vez de encogerse de hombros.
	 *
	 * Va PLEGADO a propósito: es información de respaldo, no algo que haya que leer todos
	 * los días. La tabla ya tiene bastante.
	 *
	 * @param int $comment_id Comentario.
	 * @return string HTML ya escapado.
	 */
	protected static function respaldo( $comment_id ) {
		if ( ! class_exists( 'VOPI_Prueba' ) || null === VOPI_Prueba::de( $comment_id ) ) {
			return '';
		}

		$html  = '<details style="margin-top:6px;">';
		$html .= '<summary style="cursor:pointer;color:#646970;font-size:12px;">'
			. esc_html__( 'Ver el respaldo de esta opinión', 'veltrio-verified-reviews-for-woocommerce' ) . '</summary>';
		$html .= '<table style="margin:8px 0 0;font-size:12px;border-collapse:collapse;">';
		foreach ( VOPI_Prueba::respaldo( $comment_id ) as $etiqueta => $valor ) {
			$html .= '<tr>'
				. '<td style="padding:2px 12px 2px 0;color:#646970;vertical-align:top;">' . esc_html( $etiqueta ) . '</td>'
				. '<td style="padding:2px 0;"><strong>' . esc_html( (string) $valor ) . '</strong></td>'
				. '</tr>';
		}
		$html .= '</table></details>';

		return $html;
	}

	/**
	 * Pinta la pestaña.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'No tienes permiso para moderar opiniones.', 'veltrio-verified-reviews-for-woocommerce' ) .
				'</p></div>';
			return;
		}

		$pagina      = isset( $_GET['vopi_p'] ) ? max( 1, absint( wp_unslash( $_GET['vopi_p'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pendientes  = self::pendientes( $pagina );
		$total       = self::cuantas_pendientes();
		$paginas     = max( 1, (int) ceil( $total / self::POR_PAGINA ) );

		if ( empty( $pendientes ) ) {
			echo '<div style="padding:28px;text-align:center;background:#fff;border:1px solid #dcdcde;border-radius:8px;margin-top:16px;">';
			echo '<p style="font-size:15px;margin:0 0 6px;"><strong>' .
				esc_html__( 'No hay opiniones esperando aprobación.', 'veltrio-verified-reviews-for-woocommerce' ) . '</strong></p>';
			echo '<p style="margin:0;color:#666;">' .
				esc_html__( 'Cuando un cliente deje una valoración y esté pendiente de moderar, aparecerá aquí.', 'veltrio-verified-reviews-for-woocommerce' ) .
				'</p></div>';
			return;
		}

		echo '<p style="margin:14px 0 10px;color:#666;">' .
			esc_html(
				sprintf(
					/* translators: %d: número de opiniones. */
					_n( 'Hay %d opinión esperando tu aprobación.', 'Hay %d opiniones esperando tu aprobación.', $total, 'veltrio-verified-reviews-for-woocommerce' ),
					$total
				)
			) . '</p>';

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th style="width:130px;">' . esc_html__( 'Fecha', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:180px;">' . esc_html__( 'Cliente', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:200px;">' . esc_html__( 'Producto', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:90px;">' . esc_html__( 'Nota', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Opinión', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '<th style="width:170px;">' . esc_html__( 'Acciones', 'veltrio-verified-reviews-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $pendientes as $c ) {
			$rating   = (int) get_comment_meta( $c->comment_ID, 'rating', true );
			$producto = get_the_title( $c->comment_post_ID );
			$enlace   = get_permalink( $c->comment_post_ID );

			echo '<tr>';
			echo '<td>' . esc_html( mysql2date( 'j M Y H:i', $c->comment_date ) ) . '</td>';
			echo '<td><strong>' . esc_html( $c->comment_author ) . '</strong><br><span style="color:#666;font-size:12px;">' .
				esc_html( $c->comment_author_email ) . '</span></td>';
			echo '<td><a href="' . esc_url( $enlace ) . '" target="_blank" rel="noopener">' . esc_html( $producto ) . '</a></td>';

			// Las estrellas van con su texto al lado: un icono solo no lo lee un lector de pantalla.
			echo '<td>' . self::estrellas( $rating, 17 ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput

			echo '<td>' . esc_html( wp_strip_all_tags( $c->comment_content ) ) . '</td>';

			echo '<td>';
			foreach ( array(
				'aprobar'  => array( __( 'Aprobar', 'veltrio-verified-reviews-for-woocommerce' ), 'button button-primary' ),
				'rechazar' => array( __( 'Rechazar', 'veltrio-verified-reviews-for-woocommerce' ), 'button' ),
			) as $que => $datos ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:4px;">';
				echo '<input type="hidden" name="action" value="vopi_moderar">';
				echo '<input type="hidden" name="que" value="' . esc_attr( $que ) . '">';
				echo '<input type="hidden" name="comment_id" value="' . esc_attr( $c->comment_ID ) . '">';
				wp_nonce_field( 'vopi_moderar_' . $c->comment_ID );
				echo '<button type="submit" class="' . esc_attr( $datos[1] ) . '">' . esc_html( $datos[0] ) . '</button>';
				echo '</form>';
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';

		if ( $paginas > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			for ( $i = 1; $i <= $paginas; $i++ ) {
				$url = add_query_arg(
					array( 'page' => VOPI_Settings::PAGE_SLUG, 'tab' => 'pendientes', 'vopi_p' => $i ),
					admin_url( 'admin.php' )
				);
				if ( $i === $pagina ) {
					echo '<span class="tablenav-pages-navspan button disabled">' . esc_html( $i ) . '</span> ';
				} else {
					echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $i ) . '</a> ';
				}
			}
			echo '</div></div>';
		}

		echo '<p style="margin-top:14px;color:#666;">' .
			esc_html__( 'Rechazar envía la opinión a la papelera: no se borra y se puede recuperar desde Comentarios.', 'veltrio-verified-reviews-for-woocommerce' ) .
			'</p>';
	}
}
