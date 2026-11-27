<?php
/**
 * Plantilla HTML del email de solicitud de opinión.
 *
 * Variables disponibles ($data):
 *   $data['shop_name']     string Nombre de la tienda (sin escapar).
 *   $data['body_html']     string Cuerpo ya escapado y con el enlace insertado.
 *   $data['button_text']   string Texto del botón (sin escapar).
 *   $data['button_color']  string Color de fondo del botón (hex).
 *   $data['review_link']   string URL de opinión (sin escapar).
 *   $data['show_button']   bool   Si hay que pintar el botón.
 *   $data['products_html'] string Bloque opcional de productos.
 *
 * NOTA: esta plantilla todavía NO se puede sobrescribir desde el tema.
 * El plugin la carga siempre desde su propia carpeta.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

$vopi_shop_name   = isset( $data['shop_name'] ) ? $data['shop_name'] : get_bloginfo( 'name' );
$vopi_body_html   = isset( $data['body_html'] ) ? $data['body_html'] : '';
$vopi_button_text = isset( $data['button_text'] ) ? $data['button_text'] : __( 'Dejar una opinión', 'veltrio-verified-reviews-for-woocommerce' );
$vopi_review_link = isset( $data['review_link'] ) ? $data['review_link'] : '';
$vopi_show_button = isset( $data['show_button'] ) ? (bool) $data['show_button'] : (bool) $vopi_review_link;
$vopi_products_html = isset( $data['products_html'] ) ? $data['products_html'] : '';
// Las estrellas van APARTE de los productos: son la accion que se pide y tienen que ir
// antes del boton. Cuando iban en el mismo bloque acababan debajo, y lo primero que veia
// el cliente era un boton generico en vez de la pregunta.
$vopi_stars_html   = isset( $data['stars_html'] ) ? $data['stars_html'] : '';
$vopi_button_color = isset( $data['button_color'] ) ? sanitize_hex_color( $data['button_color'] ) : '';
if ( ! $vopi_button_color ) {
	$vopi_button_color = '#7c5cfc';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo esc_html( $vopi_shop_name ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f4f6;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f6;">
		<tr>
			<td align="center" style="padding:24px 12px;">
				<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#2b2b33;box-shadow:0 1px 3px rgba(0,0,0,.06);">
					<tr>
						<td style="background:#171450;padding:20px 28px;color:#ffffff;font-size:18px;font-weight:bold;">
							<?php echo esc_html( $vopi_shop_name ); ?>
						</td>
					</tr>
					<tr>
						<td style="padding:32px 32px 8px;font-size:16px;line-height:1.65;color:#2b2b33;">
							<?php echo wp_kses_post( $vopi_body_html ); ?>

							<?php if ( $vopi_stars_html ) : ?>
								<div style="margin:26px 0 6px;text-align:center;"><?php echo wp_kses_post( $vopi_stars_html ); ?></div>
							<?php endif; ?>

							<?php if ( $vopi_review_link && $vopi_show_button ) : ?>
							<table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px 0 4px;">
								<tr>
									<td align="center" style="border-radius:10px;background:<?php echo esc_attr( $vopi_button_color ); ?>;">
										<a href="<?php echo esc_url( $vopi_review_link ); ?>" target="_blank" rel="noopener" style="display:inline-block;padding:15px 34px;color:#ffffff;text-decoration:none;font-weight:600;font-size:16px;border-radius:10px;letter-spacing:.2px;">
											<?php echo esc_html( $vopi_button_text ); ?>
										</a>
									</td>
								</tr>
							</table>
							<p style="margin:10px 0 0;font-size:13px;color:#8a8a95;">
								<?php esc_html_e( 'Le llevará menos de un minuto.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
							</p>
							<?php endif; ?>

						</td>
					</tr>
					<tr>
						<td style="padding:4px 32px 30px;">
							<?php echo wp_kses_post( $vopi_products_html ); ?>
						</td>
					</tr>
					<tr>
						<td style="padding:18px 32px 26px;font-size:12px;line-height:1.6;color:#8a8a95;border-top:1px solid #eef0f3;background:#fbfbfc;">
							Este mensaje se ha enviado desde <?php echo esc_html( $vopi_shop_name ); ?> porque realizó un pedido en nuestra tienda. Solo le pedimos una opinión honesta sobre su experiencia.
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
</body>
</html>
