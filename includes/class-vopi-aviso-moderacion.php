<?php
/**
 * El aviso de moderación de una reseña, maquetado con la identidad de la tienda.
 *
 * WordPress manda el aviso «hay una reseña esperando aprobación» en TEXTO PLANO
 * (`wp_notify_moderator`), sin logo ni estilo, y desentona al lado de los demás correos de
 * la tienda. Este componente lo sustituye SOLO para las reseñas (los comentarios de blog
 * los deja WordPress) por un correo HTML con la cabecera de la tienda —el nombre y el
 * remitente que ya usa WooCommerce, NUNCA «Veltrio»— y botones claros Aprobar / Papelera /
 * Spam. Si nuestro envío falla, se deja pasar el de WordPress: mejor uno feo que ninguno.
 *
 * @package Veltrio_Opiniones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VOPI_Aviso_Moderacion {

	public function __construct() {
		// Se engancha en la lista de destinatarios porque es el último punto antes de que
		// WordPress arme y mande el correo: ahí decidimos mandar el nuestro y vaciar la lista
		// para que no salga también el plano.
		add_filter( 'comment_moderation_recipients', array( $this, 'interceptar' ), 10, 2 );
	}

	/**
	 * @param array $destinatarios Correos a los que WordPress avisaría.
	 * @param int   $comment_id    Id del comentario en moderación.
	 * @return array Vacío si mandamos el nuestro; los originales si no procede o falla.
	 */
	public function interceptar( $destinatarios, $comment_id ) {
		if ( empty( $destinatarios ) ) {
			return $destinatarios;
		}
		if ( 'review' !== (string) get_comment_type( $comment_id ) ) {
			return $destinatarios; // No es una reseña: que WordPress mande el suyo.
		}
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return $destinatarios;
		}
		return $this->enviar( $comment, $destinatarios ) ? array() : $destinatarios;
	}

	/**
	 * @param object $comment       El comentario/reseña.
	 * @param array  $destinatarios Correos del comerciante.
	 * @return bool
	 */
	protected function enviar( $comment, $destinatarios ) {
		$comment_id  = (int) $comment->comment_ID;
		$producto    = get_the_title( $comment->comment_post_ID );
		$nota        = (int) get_comment_meta( $comment_id, 'rating', true );
		$autor       = $comment->comment_author;
		$correo      = $comment->comment_author_email;
		$texto       = $comment->comment_content;
		$shop_name   = get_bloginfo( 'name' );

		$asunto = sprintf(
			/* translators: %s: nombre del producto. */
			__( 'Una opinión sobre «%s» espera tu aprobación', 'veltrio-verified-reviews-for-woocommerce' ),
			$producto
		);

		$html = $this->maquetar( $shop_name, $producto, $nota, $autor, $correo, $texto, $comment_id );

		return (bool) wp_mail( $destinatarios, $asunto, $html, $this->headers() );
	}

	/** Cabeceras: HTML + remitente de WooCommerce (la identidad de la tienda, no Veltrio). */
	protected function headers() {
		$headers    = array( 'Content-Type: text/html; charset=UTF-8' );
		$from_name  = get_option( 'woocommerce_email_from_name' );
		$from_email = get_option( 'woocommerce_email_from_address' );
		if ( $from_email && is_email( $from_email ) ) {
			$name      = $from_name ? $from_name : get_bloginfo( 'name' );
			$headers[] = 'From: ' . $name . ' <' . $from_email . '>';
		}
		return $headers;
	}

	/** Las cinco estrellas de la nota, en HTML de correo. */
	protected function estrellas( $nota ) {
		$nota = max( 0, min( 5, (int) $nota ) );
		if ( ! $nota ) {
			return '';
		}
		return '<span style="color:#f5a623;font-size:18px;letter-spacing:2px;">'
			. str_repeat( '★', $nota ) . '<span style="color:#d8d8de;">' . str_repeat( '★', 5 - $nota ) . '</span></span>';
	}

	/** El HTML del correo, con el mismo estilo que los demás de la tienda. */
	protected function maquetar( $shop_name, $producto, $nota, $autor, $correo, $texto, $comment_id ) {
		$aprobar = admin_url( 'comment.php?action=approve&c=' . $comment_id ) . '#wpbody-content';
		$papelera = admin_url( 'comment.php?action=trash&c=' . $comment_id ) . '#wpbody-content';
		$spam    = admin_url( 'comment.php?action=spam&c=' . $comment_id ) . '#wpbody-content';
		$panel   = admin_url( 'edit-comments.php?comment_status=moderated' );

		$boton = function ( $url, $texto, $fondo, $color ) {
			return '<a href="' . esc_url( $url ) . '" style="display:inline-block;padding:11px 20px;margin:4px 6px 4px 0;'
				. 'background:' . $fondo . ';color:' . $color . ';text-decoration:none;border-radius:8px;font-size:14px;'
				. 'font-weight:bold;">' . esc_html( $texto ) . '</a>';
		};

		$estrellas = $this->estrellas( $nota );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo esc_html( $shop_name ); ?></title></head>
<body style="margin:0;padding:0;background:#f4f4f6;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f6;">
	<tr><td align="center" style="padding:24px 12px;">
		<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#2b2b33;box-shadow:0 1px 3px rgba(0,0,0,.06);">
			<tr><td style="background:#171450;padding:20px 28px;color:#ffffff;font-size:18px;font-weight:bold;"><?php echo esc_html( $shop_name ); ?></td></tr>
			<tr><td style="padding:30px 32px 8px;font-size:16px;line-height:1.6;">
				<p style="margin:0 0 6px;font-size:18px;font-weight:bold;"><?php esc_html_e( 'Una opinión espera tu aprobación', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				<p style="margin:0 0 18px;color:#6b6b76;font-size:14px;"><?php echo esc_html( $producto ); ?></p>
				<?php if ( $estrellas ) : ?><p style="margin:0 0 14px;"><?php echo wp_kses_post( $estrellas ); ?></p><?php endif; ?>
				<table role="presentation" width="100%" style="background:#f7f7fa;border-radius:10px;">
					<tr><td style="padding:16px 18px;font-size:15px;line-height:1.6;">
						<div style="color:#2b2b33;"><?php echo esc_html( $texto ); ?></div>
						<div style="margin-top:12px;color:#6b6b76;font-size:13px;">
							<?php echo esc_html( $autor ); ?><?php echo $correo ? ' · <a href="mailto:' . esc_attr( $correo ) . '" style="color:#7c5cfc;text-decoration:none;">' . esc_html( $correo ) . '</a>' : ''; ?>
						</div>
					</td></tr>
				</table>
				<p style="margin:22px 0 6px;font-weight:bold;font-size:14px;"><?php esc_html_e( '¿Qué quieres hacer?', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				<div style="margin-bottom:8px;">
					<?php
					echo wp_kses_post( $boton( $aprobar, __( 'Aprobar', 'veltrio-verified-reviews-for-woocommerce' ), '#1f9d55', '#ffffff' ) );
					echo wp_kses_post( $boton( $papelera, __( 'Papelera', 'veltrio-verified-reviews-for-woocommerce' ), '#ececef', '#2b2b33' ) );
					echo wp_kses_post( $boton( $spam, __( 'Marcar como spam', 'veltrio-verified-reviews-for-woocommerce' ), '#ececef', '#2b2b33' ) );
					?>
				</div>
			</td></tr>
			<tr><td style="padding:8px 32px 28px;font-size:13px;color:#9a9aa4;">
				<a href="<?php echo esc_url( $panel ); ?>" style="color:#7c5cfc;text-decoration:none;"><?php esc_html_e( 'Ver todas las opiniones pendientes', 'veltrio-verified-reviews-for-woocommerce' ); ?></a>
			</td></tr>
		</table>
	</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}