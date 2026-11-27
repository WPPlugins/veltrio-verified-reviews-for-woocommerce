=== Veltrio Verified Reviews for WooCommerce ===
Contributors: veltrio
Tags: woocommerce, opiniones, reseñas, email, compra verificada
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.18.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Pide opiniones honestas de producto y enseña las fechas de compra y de opinión que respaldan las reseñas recogidas por el plugin.

== Description ==

Veltrio Verified Reviews envía una solicitud configurable después de que un pedido de WooCommerce se complete. El cliente abre un enlace propio del pedido, valora los productos comprados sin crear una cuenta y el resultado se guarda como reseña nativa de WooCommerce.

En las reseñas recogidas mediante ese enlace, la ficha del producto puede mostrar debajo la fecha de compra y la fecha de la opinión. Las reseñas anteriores al plugin no reciben ese respaldo. El plugin enseña hechos que puede comprobar; no certifica que una tienda cumpla ninguna ley.

El plugin gratuito incluye:

* Espera, asunto, mensaje, texto y color del botón configurables.
* Una solicitud por pedido completado apto, con controles de reembolsos, direcciones no válidas y envíos duplicados.
* Página de opinión propia del pedido, con estrellas accesibles y sin obligar al cliente a registrarse.
* Reseñas nativas de WooCommerce que siguen pasando por la moderación, las palabras no permitidas y el antispam de WordPress.
* Prueba visible con las fechas de compra y opinión para las reseñas recogidas por el plugin.
* Fotos opcionales en JPG, PNG o WebP. Se elimina la localización antes de publicar y la foto permanece privada hasta aprobar la reseña.
* Registro de eventos de 90 días, correo de prueba, exportador y borrador de privacidad.
* Importador CSV que no se cree una marca «verificada» del fichero: comprueba las compras de la tienda antes de añadir el respaldo.
* Sección opcional de testimonios del negocio en Google, separada de las reseñas de producto y nunca marcada como compra verificada.
* Compatibilidad con HPOS.

Instalar y activar no envía solicitudes a pedidos antiguos. Las solicitudes empiezan desactivadas y la barrera de seguridad se fija al activar el plugin por primera vez.

La pantalla de ajustes enumera funciones Pro opcionales y enlaza a la [versión Pro](https://veltrio.es/product/veltrio-opina-opiniones-verificadas-para-woocommerce/). Su implementación no está incluida en este paquete de wordpress.org.

== External services ==

La herramienta opcional de testimonios de Google usa la API Places Details de Google en `maps.googleapis.com`. No hace ninguna petición automáticamente. Solo se conecta cuando un administrador introduce una clave de API de Google y el Place ID y pulsa el botón para traer opiniones.

La petición envía a Google la clave de API, el Place ID del negocio, los campos solicitados (`reviews`, `url` y `name`) y el idioma (`es`). Google devuelve la URL del perfil y hasta las reseñas que elige su API, con nombre del autor, nota, texto, fecha y URL de origen. Los testimonios devueltos se guardan en la base de datos de WordPress. Se enseñan en una sección aparte de Google y no se tratan como reseñas de producto ni como prueba de compra.

El uso de esa API está sujeto a los servicios de Google:

* Condiciones de Google Maps Platform: https://cloud.google.com/maps-platform/terms
* Política de privacidad de Google: https://policies.google.com/privacy

El plugin no hace llamadas a servidores de Veltrio. El enlace al Pro solo abre una página web normal cuando una persona lo pulsa. El correo usa la configuración `wp_mail` existente en WordPress; el plugin no elige ni conecta directamente con un proveedor de correo.

== Installation ==

1. Instala y activa WooCommerce.
2. Instala el ZIP desde «Plugins > Añadir plugin» o sube la carpeta `veltrio-verified-reviews-for-woocommerce` a `/wp-content/plugins/`.
3. Activa «Veltrio Verified Reviews for WooCommerce».
4. Abre «WooCommerce > Veltrio Verified Reviews», revisa el correo y la espera, y activa las solicitudes cuando quieras empezar.

Si la edición de pago está instalada y activa, la gratuita permanece inerte. Las dos ediciones usan los mismos ajustes y datos de reseñas.

== Frequently Asked Questions ==

= ¿Activar el plugin envía correos a clientes de pedidos antiguos? =

No. La activación guarda una barrera de seguridad, las solicitudes empiezan desactivadas y la recuperación automática no mira detrás de esa barrera. En ajustes hay un recorrido manual separado para solicitudes recientes no enviadas, de modo que un administrador pueda revisarlas antes de decidir si pone alguna en cola.

= ¿Dónde se guardan las opiniones? =

Son reseñas nativas de producto de WordPress y WooCommerce. Desinstalar el plugin nunca borra comentarios ni reseñas.

= ¿Por qué algunas reseñas no enseñan las fechas de compra y opinión? =

Solo reciben ese respaldo las reseñas cuya relación con una compra puede establecer el plugin. No añade una prueba a una reseña antigua o ajena cuando no puede comprobar su origen.

= ¿El plugin garantiza el cumplimiento legal? =

No. Expone hechos verificables de las reseñas recogidas con su enlace propio del pedido. La configuración de la tienda, las decisiones de publicación y las obligaciones legales siguen siendo responsabilidad del comerciante.

= ¿Necesito un plugin SMTP? =

No. Envía mediante `wp_mail` de WordPress. La entrega fiable depende de la configuración de correo de la tienda; se usa SMTP habitualmente, pero Veltrio Verified Reviews no lo exige.

= ¿Qué datos se envían a Google? =

Solo cuando un administrador pulsa el botón de traer: la clave configurada, el Place ID, los campos solicitados y el idioma. La sección «External services» explica también qué devuelve Google y qué se guarda.

== Changelog ==

= 0.18.5 =

* Primer paquete para wordpress.org generado desde el mismo código 0.18.5 de la edición de pago.
* Excluye todo el código Pro, de licencia, del Control Center y del actualizador propio.
* Añade convivencia segura con el paquete de pago, conservando ajustes compartidos y reseñas nativas.
* Impide que la desinstalación de una edición borre datos compartidos mientras la otra siga instalada.
