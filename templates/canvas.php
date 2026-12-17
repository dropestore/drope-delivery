<?php
/**
 * Modelo de página "DROPE Delivery: tela cheia": só o conteúdo da página,
 * sem o cabeçalho e o rodapé do tema (a loja parece um aplicativo).
 *
 * Para mudar, copie para <seu-tema>/drope-delivery/canvas.php.
 *
 * @package DropeDelivery
 */

defined( 'ABSPATH' ) || exit;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<?php wp_head(); /* O CSS da tela cheia vem pelo wp_head: Storefront\Canvas::styles(). */ ?>
</head>
<body <?php body_class( 'dd-canvas' ); ?>>
<?php wp_body_open(); ?>
<main class="dd-canvas-content" id="conteudo">
	<?php
	while ( have_posts() ) :
		the_post();
		the_content();
	endwhile;
	?>
</main>
<?php wp_footer(); ?>
</body>
</html>
