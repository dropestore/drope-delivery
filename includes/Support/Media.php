<?php
/**
 * Imagens da biblioteca de mídia do WordPress.
 *
 * O painel envia a imagem para a REST do WordPress (wp/v2/media) e guarda só
 * o id do anexo. O endereço é sempre lido do anexo aqui no servidor: nunca se
 * grava um endereço vindo do navegador.
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Support;

defined( 'ABSPATH' ) || exit;

final class Media {

	/** Imagens aceitas (o conteúdo do arquivo é conferido, não só a extensão). SVG fica de fora por segurança. */
	public const IMAGE_MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
		'gif'          => 'image/gif',
		'avif'         => 'image/avif',
	);

	/** Limite padrão por imagem (o menor entre este e o do servidor). */
	public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

	/**
	 * Imagem de um formulário do painel, no formato das telas do SaaS:
	 *
	 *  - arquivo novo em $fileKey (FormData) → vai para a biblioteca de mídia;
	 *  - $removeKey verdadeiro (ex.: remove_image) ou $fileKey vazio enviado como "" → limpa;
	 *  - $idKey com id de anexo (imagem escolhida na biblioteca) → usa o anexo;
	 *  - nada disso → array vazio (não mexe na imagem atual).
	 *
	 * @return array{image_id?:int|null, image_url?:string|null}
	 * @throws ValidationException
	 */
	public static function fromRequest( \DropeDelivery\Http\Panel\Request $request, string $fileKey = 'image', string $idKey = 'image_id', string $removeKey = 'remove_image', string $size = 'large' ): array {
		$file = $request->file( $fileKey );
		if ( null !== $file ) {
			$id    = self::upload( $file, $fileKey );
			$image = self::image( $id, $size );
			return array(
				'image_id'  => $id,
				'image_url' => $image['url'] ?? null,
			);
		}

		if ( $request->boolean( $removeKey ) ) {
			return array(
				'image_id'  => null,
				'image_url' => null,
			);
		}

		if ( $request->has( $idKey ) ) {
			return self::imageField( $request->input( $idKey ), $idKey, $size );
		}

		return array();
	}

	/**
	 * Arquivo enviado pelo painel → anexo na biblioteca de mídia (devolve o id).
	 *
	 * @param array $file item de Request::file()
	 * @throws ValidationException
	 */
	public static function upload( array $file, string $field = 'image', array $mimes = self::IMAGE_MIMES, int $maxBytes = self::MAX_IMAGE_BYTES ): int {
		if ( ! current_user_can( 'upload_files' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'Seu usuário não pode enviar arquivos. Peça ao dono da loja.' );
		}

		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, sprintf( 'O arquivo passa do limite de %s.', size_format( wp_max_upload_size() ) ) );
		}
		if ( UPLOAD_ERR_OK !== $error || empty( $file['tmp_name'] ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'O envio do arquivo falhou. Tente de novo.' );
		}

		$max = min( $maxBytes, (int) wp_max_upload_size() );
		if ( (int) $file['size'] > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, sprintf( 'O arquivo passa do limite de %s.', size_format( $max ) ) );
		}

		$name  = sanitize_file_name( (string) ( $file['name'] ?? 'imagem' ) );
		$check = wp_check_filetype_and_ext( (string) $file['tmp_name'], $name, $mimes );
		if ( empty( $check['type'] ) || ! in_array( $check['type'], $mimes, true ) ) {
			// Os formatos aceitos neste campo ("jpg|jpeg|jpe" => image/jpeg vira "JPG"): o favicon aceita ICO, por exemplo.
			$formats = array_values( array_unique( array_map( static fn ( $exts ) => strtoupper( (string) strtok( (string) $exts, '|' ) ), array_keys( $mimes ) ) ) );
			$last    = array_pop( $formats );
			$list    = $formats ? implode( ', ', $formats ) . ' ou ' . $last : (string) $last;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, sprintf( 'Use uma imagem %s.', str_replace( 'WEBP', 'WebP', $list ) ) );
		}
		if ( str_starts_with( (string) $check['type'], 'image/' ) && false === @getimagesize( (string) $file['tmp_name'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'Este arquivo não é uma imagem válida.' );
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$name = (string) $check['proper_filename'];
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$id = media_handle_sideload(
			array(
				'name'     => $name,
				'type'     => $check['type'],
				'tmp_name' => (string) $file['tmp_name'],
				'error'    => 0,
				'size'     => (int) $file['size'],
			),
			0
		);

		if ( is_wp_error( $id ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'Não foi possível salvar a imagem: ' . $id->get_error_message() );
		}

		/**
		 * Imagem enviada pelo painel do DROPE Delivery.
		 *
		 * @param int    $id    anexo
		 * @param string $field campo do formulário
		 */
		do_action( 'drope_delivery_media_uploaded', (int) $id, $field );

		return (int) $id;
	}

	/**
	 * Anexo de imagem deste site → id e endereço (null se não for imagem).
	 *
	 * @return array{id:int, url:string}|null
	 */
	public static function image( $id, string $size = 'large' ): ?array {
		$id = is_numeric( $id ) ? (int) $id : 0;
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return null;
		}
		$url = wp_get_attachment_image_url( $id, $size );
		if ( ! $url ) {
			$url = wp_get_attachment_url( $id );
		}
		return $url ? array(
			'id'  => $id,
			'url' => (string) $url,
		) : null;
	}

	/**
	 * Campo de imagem de um formulário: vazio limpa; id inválido recusa.
	 *
	 * @return array{image_id:int|null, image_url:string|null}
	 * @throws ValidationException
	 */
	public static function imageField( $id, string $field = 'image_id', string $size = 'large' ): array {
		if ( null === $id || '' === $id || 0 === $id || '0' === $id ) {
			return array(
				'image_id'  => null,
				'image_url' => null,
			);
		}
		$image = self::image( $id, $size );
		if ( null === $image ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a mensagem vai como texto no JSON da resposta ou para o log, não para HTML.
			throw ValidationException::with( $field, 'Escolha uma imagem da biblioteca de mídia.' );
		}
		return array(
			'image_id'  => $image['id'],
			'image_url' => $image['url'],
		);
	}
}
