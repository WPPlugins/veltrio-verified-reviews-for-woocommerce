<?php
/**
 * Página de opinión propia (sin login) y guardado de la reseña en el producto.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Review_Page {

	public function __construct() {
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );
		add_action( 'admin_post_nopriv_vopi_submit_review', array( $this, 'handle_submit' ) );
		add_action( 'admin_post_vopi_submit_review', array( $this, 'handle_submit' ) );
	}

	/**
	 * Si la URL trae un token válido, mostramos la página de opinión.
	 */
	public function maybe_render() {
		if ( ! isset( $_GET['vopi_review'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$order_id = absint( wp_unslash( $_GET['vopi_review'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token    = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Antes que nada: esta página lleva el nombre del cliente y lo que
		// compró. No puede quedarse cacheada en ningún sitio.
		$this->no_cachear();

		$this->render_estado( $order_id, $token );
		exit;
	}

	/**
	 * Decidir qué se le enseña a quien abre el enlace.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $token    Token de la URL.
	 */
	protected function render_estado( $order_id, $token ) {
		$order = VOPI_Tokens::validate( $order_id, $token );

		if ( $order ) {
			if ( isset( $_GET['done'] ) || 'yes' === $order->get_meta( '_veltrio_reviews_submitted' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$this->page(
					__( 'Gracias por su opinión', 'veltrio-verified-reviews-for-woocommerce' ),
					'<p>' . esc_html__( 'Hemos recibido su opinión. Gracias por ayudarnos a mejorar.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
						. $this->cupon_del_gracias( $order, false )
				);
				return;
			}
			$this->form( $order );
			return;
		}

		// El token no sirve. El motivo importa: no es lo mismo haber opinado ya
		// que haber copiado mal el enlace o que se le haya pasado el plazo.
		$pedido = wc_get_order( absint( $order_id ) );

		if ( $pedido && 'yes' === $pedido->get_meta( '_veltrio_reviews_submitted' ) ) {
			$this->page(
				__( 'Gracias por su opinión', 'veltrio-verified-reviews-for-woocommerce' ),
				'<p>' . esc_html__( 'Ya hemos recibido su opinión sobre este pedido. Gracias por ayudarnos a mejorar.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
					// Aquí SOLO se enseña el cupón ya emitido, nunca se emite uno nuevo: a esta
					// rama se llega sin token válido, y emitir desde aquí regalaría un descuento
					// a cualquiera que acertase un número de pedido ya valorado. Y solo con el
					// pase de un solo uso de la redirección tras opinar (hallazgo 3).
					. ( self::gastar_pase_gracias( (int) $order_id ) ? $this->cupon_del_gracias( $pedido, false ) : '' )
			);
			return;
		}

		// Fuera de la ventana legal: el enlace es correcto, pero la ley ya no admite la
		// resena. Se le dice al cliente lo que hay, sin echarle la culpa ni marearle: no ha
		// hecho nada mal, simplemente ha pasado el plazo.
		if ( 'fuera_de_plazo' === VOPI_Tokens::motivo( $order_id, $token ) ) {
			status_header( 410 );
			$this->page(
				__( 'Ya ha pasado el plazo para opinar', 'veltrio-verified-reviews-for-woocommerce' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %d: días de la ventana legal. */
						__( 'Las opiniones tienen que referirse a compras de los últimos %d días, así que esta ya no se puede publicar.', 'veltrio-verified-reviews-for-woocommerce' ),
						(int) VOPI_Tokens::dias_ventana_legal()
					)
				) . '</p>'
				. '<p>' . esc_html__( 'No es cosa suya: es el plazo que marca la normativa española de reseñas. Gracias de todas formas por querer ayudarnos.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
			);
			return;
		}

		if ( 'caducado' === VOPI_Tokens::motivo( $order_id, $token ) ) {
			status_header( 410 );
			$this->page(
				__( 'El enlace ha caducado', 'veltrio-verified-reviews-for-woocommerce' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %d: días de validez del enlace. */
						__( 'Este enlace de opinión ha caducado: por seguridad los enviamos con una validez de %d días.', 'veltrio-verified-reviews-for-woocommerce' ),
						(int) VOPI_Tokens::dias_validez()
					)
				) . '</p>'
				. '<p>' . esc_html__( 'Si quiere dejar su opinión, puede hacerlo desde la ficha del producto en nuestra tienda.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
			);
			return;
		}

		status_header( 403 );
		$this->page(
			__( 'Enlace no válido', 'veltrio-verified-reviews-for-woocommerce' ),
			'<p>' . esc_html__( 'Este enlace de opinión no es válido. Compruebe que lo ha copiado entero desde el correo; algunos programas de correo lo parten en dos líneas.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
		);
	}

	/**
	 * Declarar la página como NO cacheable, por todas las vías.
	 *
	 * La página de opinión muestra el nombre del cliente y los productos que
	 * compró. `nocache_headers()` por sí solo no basta: los plugins de caché de
	 * página y los CDN en modo «cachear todo» pueden guardar la respuesta antes
	 * de mirar las cabeceras, y servírsela al siguiente visitante que abra la
	 * misma URL. Con `DONOTCACHEPAGE` y el aviso a LiteSpeed se cierra esa vía.
	 */
	protected function no_cachear() {
		// La respetan LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache,
		// Comet Cache y la mayoría de hostings gestionados.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante interoperable que consultan los plugins de caché; no es propia de Veltrio.
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante interoperable que consultan los plugins de caché; no es propia de Veltrio.
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante interoperable que consultan los plugins de caché; no es propia de Veltrio.
		}

		// LiteSpeed necesita además que se le diga por su propia acción.
		do_action( 'litespeed_control_set_nocache', 'Veltrio Verified Reviews: página de opinión personal con token' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Acción pública de LiteSpeed Cache, no es un hook definido por este plugin.

		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Accel-Expires: 0' );          // nginx / proxys
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'Referrer-Policy: no-referrer' ); // que el token no viaje en el Referer
		}
	}

	/**
	 * Formulario de opinión con estrellas por producto.
	 *
	 * @param WC_Order $order Pedido.
	 */
	protected function form( $order ) {
		$products = $this->order_products( $order );
		$settings = VOPI_Settings::get_settings();

		if ( empty( $products ) ) {
			// No mantener abierto un enlace que ya no permite hacer nada. Puede ocurrir tras
			// un guardado parcial completado en otra pestaña, o si todos los productos se
			// cerraron/excluyeron después de enviar el correo.
			$order->update_meta_data( '_veltrio_reviews_submitted', 'yes' );
			$order->update_meta_data( '_veltrio_reviews_submitted_at', time() );
			$order->save();

			// Este cierre ocurre en un GET cuando otra pestaña ya guardó la opinión o ya no
			// queda ningún producto elegible. Es el mismo final válido que el POST: si existe
			// una opinión acreditada, se usa la misma emisión idempotente y su misma reserva.
			if ( class_exists( 'VOPI_Cupon' ) ) {
				VOPI_Cupon::emitir(
					$order,
					VOPI_Settings::get_settings()
				);
			}
			VOPI_Tokens::revoke( $order );
			$this->page(
				__( 'Sin productos', 'veltrio-verified-reviews-for-woocommerce' ),
				'<p>' . esc_html__( 'Este pedido no tiene productos que valorar.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>'
			);
			return;
		}

		ob_start();
		$err = isset( $_GET['err'] ) ? sanitize_key( wp_unslash( $_GET['err'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'stars' === $err || '1' === $err ) {
			echo '<p class="vopi-aviso">' . esc_html__( 'Elija al menos una estrella para enviar su opinión.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';
		} elseif ( 'save' === $err ) {
			echo '<p class="vopi-aviso">' . esc_html__( 'No hemos podido guardar su opinión. No ha sido cosa suya: ha fallado por nuestro lado. Puede volver a intentarlo.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';
		} elseif ( 'partial' === $err ) {
			echo '<p class="vopi-aviso">' . esc_html__( 'Hemos guardado parte de su opinión, pero no toda. Puede volver a enviar la que falta.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';
		}
		?>
		<?php
		// `enctype` NO es opcional: sin él el campo de foto se pinta, el cliente elige su
		// imagen, pulsa enviar y el fichero NO LLEGA. Ni error ni aviso: la opinión se
		// guarda sin foto y nadie entiende por qué. Es el fallo silencioso de manual.
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'vopi_submit_review_' . $order->get_id() ); ?>
			<input type="hidden" name="action" value="vopi_submit_review">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
			<input type="hidden" name="t" value="<?php echo esc_attr( $order->get_meta( '_veltrio_reviews_token' ) ); ?>">

			<p>
				<?php
				printf(
					/* translators: %s: nombre del cliente. */
					esc_html__( 'Hola %s. Cuéntenos qué le ha parecido lo que compró.', 'veltrio-verified-reviews-for-woocommerce' ),
					esc_html( $order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'cliente', 'veltrio-verified-reviews-for-woocommerce' ) )
				);
				?>
			</p>

			<?php
			// La nota que venia pulsada desde el correo. Se valida aqui: cualquier cosa
			// que no sea 1..5 se ignora y el formulario sale vacio, como siempre.
			$pre = isset( $_GET['pre'] ) ? absint( wp_unslash( $_GET['pre'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $pre < 1 || $pre > 5 ) {
				$pre = 0;
			}
			?>
			<?php foreach ( $products as $pid => $p ) : ?>
				<div class="vopi-product">
					<fieldset class="vopi-fieldset">
						<legend class="vopi-product-name"><?php echo esc_html( $p['name'] ); ?></legend>
						<div class="vopi-stars">
							<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
								<?php
								/* translators: %d: número de estrellas. */
								$etiqueta = sprintf( _n( '%d estrella', '%d estrellas', $i, 'veltrio-verified-reviews-for-woocommerce' ), $i );
								?>
								<input type="radio" id="vopi-<?php echo esc_attr( $pid . '-' . $i ); ?>" name="rating[<?php echo esc_attr( $pid ); ?>]" value="<?php echo esc_attr( $i ); ?>"<?php checked( $pre, $i ); ?>>
								<label for="vopi-<?php echo esc_attr( $pid . '-' . $i ); ?>">
									<span aria-hidden="true">&#9733;</span>
									<span class="vopi-solo-lector"><?php echo esc_html( $etiqueta ); ?></span>
								</label>
							<?php endfor; ?>
						</div>
						<label class="vopi-label-texto" for="vopi-texto-<?php echo esc_attr( $pid ); ?>">
							<?php
							printf(
								/* translators: %s: nombre del producto. */
								esc_html__( 'Su opinión sobre %s (opcional)', 'veltrio-verified-reviews-for-woocommerce' ),
								esc_html( $p['name'] )
							);
							?>
						</label>
						<textarea id="vopi-texto-<?php echo esc_attr( $pid ); ?>" name="comment[<?php echo esc_attr( $pid ); ?>]" rows="3" maxlength="2000"></textarea>
						<?php if ( VOPI_Foto::activa( $settings ) ) : ?>
							<label class="vopi-label-texto" for="vopi-foto-<?php echo esc_attr( $pid ); ?>">
								<?php esc_html_e( 'Una foto del producto (opcional)', 'veltrio-verified-reviews-for-woocommerce' ); ?>
							</label>
							<input type="file" id="vopi-foto-<?php echo esc_attr( $pid ); ?>"
								name="vopi_foto[<?php echo esc_attr( $pid ); ?>]"
								accept="image/jpeg,image/png,image/webp">
							<p class="vopi-ayuda-foto" style="font-size:13px;color:#5a5a66;margin:4px 0 0;">
								<?php
								printf(
									/* translators: %d: megabytes. */
									esc_html__( 'JPG, PNG o WEBP, hasta %d MB. Se publica junto a su opinión.', 'veltrio-verified-reviews-for-woocommerce' ),
									(int) ( VOPI_Foto::MAX_BYTES / 1048576 )
								);
								?>
							</p>
						<?php endif; ?>
					</fieldset>
				</div>
			<?php endforeach; ?>

			<button type="submit" class="vopi-submit"><?php esc_html_e( 'Enviar mi opinión', 'veltrio-verified-reviews-for-woocommerce' ); ?></button>
		</form>
		<?php
		$this->page( 'Deja tu opinión', ob_get_clean() );
	}

	/**
	 * Procesar el envío del formulario.
	 */
	public function handle_submit() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		check_admin_referer( 'vopi_submit_review_' . $order_id );

		$token = isset( $_POST['t'] ) ? sanitize_text_field( wp_unslash( $_POST['t'] ) ) : '';
		$order = VOPI_Tokens::validate( $order_id, $token );

		if ( ! $order ) {
			wp_die( esc_html__( 'Enlace de opinión no válido.', 'veltrio-verified-reviews-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		// Ya enviado: no hay nada más que hacer. Sin token en la URL, que a estas
		// alturas está revocado y no queremos que se regenere.
		if ( 'yes' === $order->get_meta( '_veltrio_reviews_submitted' ) ) {
			wp_safe_redirect( VOPI_Tokens::url_sin_token( $order_id ) . '&done=1' );
			exit;
		}

		// Candado ATÓMICO contra doble clic y peticiones simultáneas.
		// add_option se apoya en el índice UNIQUE de option_name: solo una
		// petición puede crearlo. get/set_transient no es atómico y dejaba una
		// ventana por la que se colaban reseñas duplicadas.
		if ( ! self::adquirir_candado( $order_id ) ) {
			wp_safe_redirect( VOPI_Tokens::url_sin_token( $order_id ) . '&done=1' );
			exit;
		}

		// Con el candado en la mano, releemos el pedido: entre que se pintó el
		// formulario y llegó este POST, otra petición pudo completarlo.
		$order = VOPI_Tokens::validate( $order_id, $token );
		if ( ! $order || 'yes' === $order->get_meta( '_veltrio_reviews_submitted' ) ) {
			wp_safe_redirect( VOPI_Tokens::url_sin_token( $order_id ) . '&done=1' );
			exit;
		}

		// No aceptar valoraciones si el pedido ya no está completado (cancelado,
		// reembolsado) o si se le ha devuelto dinero al cliente después de que
		// se le enviara el correo.
		if ( ! $order->has_status( 'completed' ) || VOPI_Sender::tiene_reembolso( $order ) ) {
			self::soltar_candado( $order_id );
			wp_die( esc_html__( 'Este pedido ya no admite valoración.', 'veltrio-verified-reviews-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$ratings  = isset( $_POST['rating'] ) && is_array( $_POST['rating'] ) ? wp_unslash( $_POST['rating'] ) : array(); // phpcs:ignore
		$comments = isset( $_POST['comment'] ) && is_array( $_POST['comment'] ) ? wp_unslash( $_POST['comment'] ) : array(); // phpcs:ignore

		$intentadas = 0;   // valoraciones que el cliente sí marcó
		$saved      = 0;   // guardadas ahora o ya existentes para un intento repetido
		$pendientes = 0;   // guardadas pero a la espera de moderación
		$rechazadas = 0;   // rechazadas por el filtro de comentarios de WordPress
		$fallidas   = 0;   // error al guardar
		$rated_pids = array();

		foreach ( $this->order_products( $order ) as $pid => $p ) {
			$rating = isset( $ratings[ $pid ] ) ? absint( $ratings[ $pid ] ) : 0;
			if ( $rating < 1 || $rating > 5 ) {
				continue;
			}
			$intentadas++;

			// La lista del formulario es solo una ayuda para el cliente. La regla vive en el
			// servidor: un POST fabricado tampoco puede volver a valorar el mismo producto
			// con el mismo pedido.
			if ( self::opinion_de_pedido_existe( $order_id, $pid ) ) {
				// Entre construir la lista y llegar aquí otra ejecución pudo guardarla. Para
				// decidir si ESTE envío fue parcial cuenta como hecha, nunca como fallo.
				$saved++;
				continue;
			}

			// Respetar que el comerciante haya cerrado las valoraciones.
			if ( function_exists( 'comments_open' ) && ! comments_open( $pid ) ) {
				$rechazadas++;
				continue;
			}

			$text = isset( $comments[ $pid ] ) ? sanitize_textarea_field( $comments[ $pid ] ) : '';
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, 2000 );
			}

			// wp_new_comment (y NO wp_insert_comment) es lo que hace pasar la
			// reseña por el filtro de palabras no permitidas, el control de
			// duplicados, el de inundación y los plugins antispam (Akismet).
			// La petición ya está autenticada por el token del pedido y serializada por su
			// candado. El anti-flood global de WordPress no debe confundir las reseñas de dos
			// productos del MISMO pedido con spam; el resto del pipeline (moderación, lista de
			// palabras, duplicados y Akismet) sigue pasando por wp_new_comment().
			add_filter( 'wp_is_comment_flood', array( __CLASS__, 'permitir_resenas_del_pedido' ), 99, 3 );
			try {
				$comment_id = wp_new_comment(
					array(
						'comment_post_ID'      => $pid,
						'comment_author'       => $order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'Cliente', 'veltrio-verified-reviews-for-woocommerce' ),
						'comment_author_email' => $order->get_billing_email(),
						'comment_author_url'   => '',
						'comment_content'      => $text,
						'comment_type'         => 'review',
						'comment_parent'       => 0,
						'user_id'              => $order->get_customer_id(),
					),
					true
				);
			} finally {
				remove_filter( 'wp_is_comment_flood', array( __CLASS__, 'permitir_resenas_del_pedido' ), 99 );
			}

			if ( is_wp_error( $comment_id ) || ! $comment_id ) {
				$rechazadas++;
				continue;
			}

			// EL CUARTO PARAMETRO NO ES ADORNO: `unique = true`.
			//
			// 16-ago-2026, visto en veltrio.es: la pantalla de cumplimiento decia
			// «Opiniones de compra verificada 3 / 2» — mas verificadas que opiniones, que es
			// imposible. WooCommerce marca `verified` y `rating` por su cuenta al guardar la
			// resena (`WC_Comments`), asi que estas lineas anadian una SEGUNDA fila con la
			// misma clave. Los recuentos van con JOIN sobre commentmeta: dos filas de la
			// misma resena se cuentan como dos resenas.
			//
			// Con `rating` es peor que un numero feo: la media de estrellas del producto la
			// calcula WooCommerce sumando esas filas, y una duplicada pesa el doble.
			add_comment_meta( $comment_id, 'rating', $rating, true );
			add_comment_meta( $comment_id, 'verified', 1, true );

			// LA PRUEBA DE LA OPINIÓN. Se guarda AQUÍ, en el momento, porque es el único
			// instante en el que se sabe con certeza de qué pedido viene: el enlace estaba
			// firmado y atado a él. Reconstruirlo después sería adivinar.
			//
			// Con esto, debajo de cada reseña se puede enseñar CUÁNDO se compró y CUÁNDO se
			// opinó, no un «compra verificada» genérico que dice cualquiera. Y si algún día
			// le reclaman al comerciante una reseña, tiene con qué responder.
			//
			// Se guardan las fechas y no solo el número de pedido a propósito: un pedido se
			// puede borrar —o anonimizar por una solicitud de RGPD— y la reseña se queda.
			// Si la prueba dependiera de ir a buscar el pedido, desaparecería con él.
			add_comment_meta( $comment_id, VOPI_Prueba::META_PEDIDO, $order->get_id(), true );
			$creado = $order->get_date_created();
			if ( $creado ) {
				add_comment_meta( $comment_id, VOPI_Prueba::META_COMPRA, $creado->getTimestamp(), true );
			}
			add_comment_meta( $comment_id, VOPI_Prueba::META_OPINION, time(), true );

			// La foto, si la mandó y si la tienda las acepta. Nunca puede tirar la opinión:
			// si algo falla con la imagen se anota el motivo y la valoración se queda.
			if ( class_exists( 'VOPI_Foto' ) && VOPI_Foto::activa( VOPI_Settings::get_settings() ) ) {
				VOPI_Foto::guardar( $pid, $comment_id, $order_id );
			}

			// PRO — aviso inmediato si la valoración es baja. Va ANTES de la moderación a
			// propósito: si esperase a que la opinión se apruebe, se perdería justo el margen
			// de reacción que hace que esto sirva para algo.
			if ( class_exists( 'VOPI_Alerta' ) ) {
				VOPI_Alerta::enviar( $order, $pid, $rating, $text, VOPI_Settings::get_settings() );
			}

			$rated_pids[] = $pid;
			$saved++;

			$c = get_comment( $comment_id );
			if ( $c && 1 !== (int) $c->comment_approved ) {
				$pendientes++;
			}
		}

		// Recalcular la media y el contador de valoraciones del producto en WooCommerce.
		if ( $saved > 0 && class_exists( 'WC_Comments' ) ) {
			foreach ( array_unique( $rated_pids ) as $rated_pid ) {
				WC_Comments::clear_transients( $rated_pid );
			}
		}

		// La semántica histórica del formulario permite valorar solo parte de un pedido: un
		// producto OMITIDO no es un fallo. «Parcial» significa exclusivamente que algo que el
		// cliente intentó enviar no se guardó. `order_products()` se conserva para F1: decide
		// si un POST vacío aún tiene algo que ofrecer y excluye opinados, cerrados y excluidos.
		$productos_pendientes = $this->order_products( $order );

		// Caso 1: el cliente no marcó ninguna estrella y todavía queda algo por valorar.
		if ( 0 === $intentadas && ! empty( $productos_pendientes ) ) {
			self::soltar_candado( $order_id );
			wp_safe_redirect( VOPI_Tokens::url( $order ) . '&err=stars' );
			exit;
		}

		// Caso 2: marcó estrellas pero no se guardó ninguna. NO es culpa suya.
		if ( $intentadas > 0 && 0 === $saved ) {
			self::soltar_candado( $order_id );
			VOPI_Logger::log(
				$order_id,
				'error',
				sprintf( /* translators: 1: valoraciones enviadas, 2: rechazadas. */ __( 'No se pudo guardar ninguna de las %1$d valoraciones enviadas por el cliente (%2$d rechazadas o con error).', 'veltrio-verified-reviews-for-woocommerce' ), $intentadas, $rechazadas + $fallidas )
			);
			wp_safe_redirect( VOPI_Tokens::url( $order ) . '&err=save' );
			exit;
		}

		// Caso 3: falló al menos una valoración INTENTADA. No quemamos el enlace: el
		// cliente debe poder volver y reintentar solamente lo que no entró.
		if ( $saved < $intentadas ) {
			self::soltar_candado( $order_id );
			VOPI_Logger::log(
				$order_id,
				'error',
				sprintf( /* translators: 1: guardadas, 2: valoraciones intentadas. */ __( 'Guardadas %1$d de %2$d valoraciones enviadas. El enlace sigue activo para reintentar el resto.', 'veltrio-verified-reviews-for-woocommerce' ), $saved, $intentadas )
			);
			wp_safe_redirect( VOPI_Tokens::url( $order ) . '&err=partial' );
			exit;
		}

		// Caso 4: todo guardado.
		$order->update_meta_data( '_veltrio_reviews_submitted', 'yes' );
		$order->update_meta_data( '_veltrio_reviews_submitted_at', time() );
		$order->save();

		// 23-sep-2026 (revisión Codex, MEDIO 12): el cupón se emite AQUÍ, con el enlace todavía
		// válido. Después se revoca y la página de gracias entra por la rama de «token no
		// válido», que solo ENSEÑA un cupón ya emitido (y así debe seguir: emitir desde ahí
		// regalaría descuentos a quien acierte un número de pedido). `emitir()` es idempotente
		// y lleva dentro la puerta del Pro y el ajuste.
		if ( class_exists( 'VOPI_Cupon' ) ) {
			VOPI_Cupon::emitir( $order, VOPI_Settings::get_settings() );
		}

		// El enlace ya ha cumplido su función: se revoca para que no siga siendo
		// un pase abierto a los datos del pedido.
		VOPI_Tokens::revoke( $order );

		VOPI_Logger::log(
			$order_id,
			'review',
			sprintf(
				/* translators: 1: número de valoraciones, 2: nota sobre moderación. */ __( '%1$d valoración(es) guardada(s)%2$s.', 'veltrio-verified-reviews-for-woocommerce' ),
				$saved,
				$pendientes ? sprintf( /* translators: %d: valoraciones pendientes. */ __( ', %d pendiente(s) de moderación', 'veltrio-verified-reviews-for-woocommerce' ), $pendientes ) : ''
			)
		);

		// Segunda revisión (23-sep-2026, hallazgo 3): el código del cupón solo se enseña con un
		// PASE de un solo uso que viaja en esta redirección. Sin él, la página de gracias (a la
		// que se llega sin token, ya revocado) no enseña ningún código: si no, cualquiera podía
		// recorrer números de pedido y leer los cupones de otros clientes.
		$pase = wp_generate_password( 24, false, false );
		set_transient( self::TRANSIENT_PASE_GRACIAS . $order_id, hash( 'sha256', $pase ), 15 * MINUTE_IN_SECONDS );

		wp_safe_redirect( VOPI_Tokens::url_sin_token( $order_id ) . '&done=1&g=' . rawurlencode( $pase ) );
		exit;
	}

	/** Prefijo del transitorio con la huella del pase de un solo uso de la página de gracias. */
	const TRANSIENT_PASE_GRACIAS = 'vopi_gracias_';

	/**
	 * ¿Trae la petición el pase de un solo uso de este pedido? Si sí, lo gasta.
	 *
	 * @param int $order_id Pedido.
	 * @return bool
	 */
	protected static function gastar_pase_gracias( $order_id ) {
		$pase = isset( $_GET['g'] ) ? sanitize_text_field( wp_unslash( $_GET['g'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pase de un solo uso para una pantalla pública, no una acción autenticada.
		if ( '' === $pase ) {
			return false;
		}
		$clave  = self::TRANSIENT_PASE_GRACIAS . absint( $order_id );
		$huella = get_transient( $clave );
		if ( ! is_string( $huella ) || ! hash_equals( $huella, hash( 'sha256', $pase ) ) ) {
			return false;
		}
		delete_transient( $clave );
		return true;
	}

	/**
	 * El cupón que se enseña en la pantalla del «gracias» (función Pro).
	 *
	 * Se emite AQUI y no al guardar la valoración por un motivo concreto: `handle_submit()`
	 * termina en un `wp_safe_redirect`, así que el cliente nunca vería en esa petición lo que
	 * se le hubiera generado. Emitirlo en la pantalla que lo enseña garantiza que no se crea
	 * un cupón que el cliente no llega a leer.
	 *
	 * Es seguro llamarlo cada vez que se pinta la página: `VOPI_Cupon::emitir()` guarda el
	 * código en el pedido y devuelve SIEMPRE el mismo. Recargar no regala otro.
	 *
	 * @param WC_Order $order  Pedido.
	 * @param bool     $emitir Si se puede crear el cupón (solo con token válido).
	 * @return string HTML, o cadena vacía si no hay cupón.
	 */
	protected function cupon_del_gracias( $order, $emitir = true ) {
		if ( ! class_exists( 'VOPI_Cupon' ) ) {
			return '';
		}

		$settings = VOPI_Settings::get_settings();
		$codigo   = $emitir
			? VOPI_Cupon::emitir( $order, $settings )
			: (string) $order->get_meta( VOPI_Cupon::META );

		return VOPI_Cupon::render_gracias( $codigo, $settings );
	}

	/**
	 * Reserva el turno de este pedido de forma atómica.
	 *
	 * @param int $order_id Pedido.
	 * @return bool true si esta petición se queda con el turno.
	 */
	protected static function adquirir_candado( $order_id ) {
		$clave = 'vopi_lock_' . absint( $order_id );

		if ( add_option( $clave, time(), '', 'no' ) ) {
			return true;
		}

		// Ya existe. Si es de hace mucho, la petición que lo puso murió: lo tomamos.
		$puesto = (int) get_option( $clave, 0 );
		if ( $puesto && ( time() - $puesto ) > 2 * MINUTE_IN_SECONDS ) {
			update_option( $clave, time() );
			return true;
		}

		return false;
	}

	/**
	 * Libera el turno para que el cliente pueda reintentar.
	 *
	 * @param int $order_id Pedido.
	 */
	protected static function soltar_candado( $order_id ) {
		delete_option( 'vopi_lock_' . absint( $order_id ) );
	}

	/**
	 * Productos únicos del pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return array id => array('name'=>...)
	 */
	protected function order_products( $order ) {
		$out = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_callable( array( $item, 'get_product' ) ) ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$pid = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			if ( isset( $out[ $pid ] ) ) {
				continue;
			}
			if ( ( class_exists( 'VOPI_Exclusion' ) && VOPI_Exclusion::excluido( $pid ) )
				|| ( function_exists( 'comments_open' ) && ! comments_open( $pid ) )
				|| self::opinion_de_pedido_existe( $order->get_id(), $pid ) ) {
				continue;
			}
			$out[ $pid ] = array( 'name' => $product->get_name() );
		}
		return $out;
	}

	/**
	 * ¿Este pedido ya dejó una reseña para el producto?
	 *
	 * Se incluyen todos los estados: poner la primera reseña en pendiente, spam o papelera
	 * no puede convertir el mismo enlace de compra en una fuente de reseñas ilimitadas.
	 *
	 * @param int $order_id   Pedido que acredita la opinión.
	 * @param int $product_id Producto valorado.
	 * @return bool
	 */
	protected static function opinion_de_pedido_existe( $order_id, $product_id ) {
		$encontradas = get_comments(
			array(
				'post_id'    => absint( $product_id ),
				'type'       => 'review',
				// 'any', no 'all': en WordPress 'all' = pendientes + aprobadas y deja fuera spam
				// y papelera, así que una opinión mandada a spam permitía crear otra.
				'status'     => 'any',
				'number'     => 1,
				'count'      => true,
				'meta_key'   => VOPI_Prueba::META_PEDIDO, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => absint( $order_id ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		return (int) $encontradas > 0;
	}

	/**
	 * El token y el candado del pedido ya autentican y serializan estas inserciones.
	 *
	 * Callback público porque WP_Hook lo invoca desde fuera de la clase.
	 *
	 * @return bool
	 */
	public static function permitir_resenas_del_pedido() {
		return false;
	}

	/**
	 * Página HTML autónoma (independiente del tema, funciona en cualquier sitio).
	 *
	 * @param string $title   Título.
	 * @param string $content HTML interno (ya seguro).
	 */
	protected function page( $title, $content ) {
		$shop = get_bloginfo( 'name' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $title . ' - ' . $shop ); ?></title>
	<?php
	// Página autónoma (sin wp_head del tema): su hoja se registra y se imprime aquí mismo.
	wp_register_style( 'vopi-pagina-opinion', VOPI_URL . 'assets/pagina-opinion.css', array(), VOPI_VERSION );
	wp_print_styles( 'vopi-pagina-opinion' );
	?>
</head>
<body>
	<div class="vopi-wrap">
		<div class="vopi-card">
			<div class="vopi-head"><?php echo esc_html( $shop ); ?></div>
			<div class="vopi-body">
				<?php
				// $content lo genera esta misma clase con escapado (esc_html/esc_attr/esc_url).
				echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
			<div class="vopi-foot">
				<?php
				printf(
					/* translators: %s: nombre de la tienda. */
					esc_html__( 'Su opinión honesta nos ayuda a mejorar. %s.', 'veltrio-verified-reviews-for-woocommerce' ),
					esc_html( $shop )
				);
				?>
			</div>
		</div>
	</div>
</body>
</html>
		<?php
	}
}
