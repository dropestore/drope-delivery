<?php
/**
 * Roteador do painel: caminhos virtuais (/dashboard/coupons/12) → controladores.
 *
 * O núcleo, o PRO e os addons registram as suas rotas no gancho
 * "drope_delivery_panel_routes". Recurso que o site ainda não tem (PRO ou
 * addon) responde com a tela de "Liberar recurso" em vez de 404.
 *
 *   add_action('drope_delivery_panel_routes', function (Router $r) {
 *       $r->get('/dashboard/kds', [KdsController::class, 'index'])->can('drope_kitchen')->module('kds');
 *   });
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Http\Panel;

use DropeDelivery\Core\Modules;
use DropeDelivery\Database\DatabaseException;
use DropeDelivery\Support\ValidationException;

defined( 'ABSPATH' ) || exit;

final class Router {

	private static ?self $instance = null;

	/** @var Route[] */
	private array $routes = array();

	/** @var array<string, string> prefixo de caminho → módulo bloqueado */
	private array $locked = array();

	private array $groupStack = array();

	private bool $booted = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Carrega as rotas (uma vez por requisição). */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		/**
		 * Registre aqui as rotas do painel.
		 *
		 * @param Router $router
		 */
		do_action( 'drope_delivery_panel_routes', $this );
	}

	// ── Registro ────────────────────────────────────────────────────────────

	public function get( string $path, $handler ): Route {
		return $this->add( 'GET', $path, $handler );
	}

	public function post( string $path, $handler ): Route {
		return $this->add( 'POST', $path, $handler );
	}

	public function put( string $path, $handler ): Route {
		return $this->add( 'PUT', $path, $handler );
	}

	public function patch( string $path, $handler ): Route {
		return $this->add( 'PATCH', $path, $handler );
	}

	public function delete( string $path, $handler ): Route {
		return $this->add( 'DELETE', $path, $handler );
	}

	/**
	 * Agrupa rotas com o mesmo prefixo, capacidade ou módulo.
	 *
	 * @param array{prefix?:string, can?:string, module?:string} $attributes
	 */
	public function group( array $attributes, callable $callback ): void {
		$this->groupStack[] = $attributes;
		$callback( $this );
		array_pop( $this->groupStack );
	}

	/**
	 * Marca caminhos de um recurso que este site ainda não tem: a tela mostra
	 * o que o recurso faz e como liberar (PRO ou addon).
	 */
	public function locked( string $prefix, string $module ): void {
		$this->locked[ '/' . trim( $prefix, '/' ) ] = $module;
	}

	private function add( string $method, string $path, $handler ): Route {
		$prefix     = '';
		$capability = null;
		$module     = null;

		foreach ( $this->groupStack as $group ) {
			if ( ! empty( $group['prefix'] ) ) {
				$prefix .= '/' . trim( $group['prefix'], '/' );
			}
			if ( ! empty( $group['can'] ) ) {
				$capability = $group['can'];
			}
			if ( ! empty( $group['module'] ) ) {
				$module = $group['module'];
			}
		}

		$route = new Route( $method, $prefix . '/' . ltrim( $path, '/' ), $handler );
		if ( null !== $capability ) {
			$route->can( $capability );
		}
		if ( null !== $module ) {
			$route->module( $module );
		}

		// A primeira rota que casar atende (como no Laravel). Quem precisa passar
		// na frente de uma rota do núcleo registra no gancho com prioridade < 10.
		$this->routes[] = $route;

		return $route;
	}

	// ── Atendimento ─────────────────────────────────────────────────────────

	public function dispatch( Request $request ): Response {
		$this->boot();

		try {
			foreach ( $this->routes as $route ) {
				$params = $route->match( $request->method(), $request->path() );
				if ( null === $params ) {
					continue;
				}

				if ( '' !== $route->module && ! Modules::active( $route->module ) ) {
					return $this->lockedResponse( $request, $route->module );
				}

				if ( ! current_user_can( $route->capability ) ) {
					throw HttpException::forbidden();
				}

				$request->setParams( $params );

				return $this->call( $route->handler, $request, $params );
			}

			// Nenhuma rota: talvez seja de um recurso que ainda não foi liberado.
			// Recurso ligado e rota que não existe nele é 404, não 403.
			foreach ( $this->locked as $prefix => $module ) {
				if ( ( $request->path() === $prefix || str_starts_with( $request->path(), $prefix . '/' ) ) && ! Modules::active( $module ) ) {
					return $this->lockedResponse( $request, $module );
				}
			}

			throw HttpException::notFound( 'Esta tela não existe.' );
		} catch ( ValidationException $e ) {
			return Response::errors( $e->errors(), $e->getMessage() );
		} catch ( \DropeDelivery\Orders\PlacementException $e ) {
			if ( 422 === $e->status() ) {
				$errors = array();
				foreach ( $e->errors() as $error ) {
					$field = ! empty( $error['field'] ) ? (string) $error['field'] : 'order';
					if ( ! isset( $errors[ $field ] ) ) {
						$errors[ $field ] = (string) $error['message'];
					}
				}
				return Response::errors( $errors, $e->getMessage() );
			}
			return Response::error( $e->status(), $e->getMessage() );
		} catch ( HttpException $e ) {
			return Response::error( $e->status(), $e->getMessage() );
		} catch ( DatabaseException $e ) {
			$this->log( $e );
			return Response::error( 500, 'Não foi possível salvar agora. Tente de novo em instantes.' );
		} catch ( \Throwable $e ) {
			$this->log( $e );
			return Response::error( 500, 'Algo deu errado. Tente de novo.' );
		}
	}

	private function call( $handler, Request $request, array $params ): Response {
		if ( is_array( $handler ) && is_string( $handler[0] ) ) {
			$handler = array( new $handler[0](), $handler[1] );
		}

		$result = call_user_func_array( $handler, array_merge( array( $request ), array_values( $params ) ) );

		if ( $result instanceof Response ) {
			return $result;
		}

		// Controlador devolveu dados crus: vira JSON.
		return Response::json( $result );
	}

	private function lockedResponse( Request $request, string $module ): Response {
		$info = Modules::info( $module );

		if ( $request->isGet() ) {
			return Response::page(
				'Core/Locked',
				array(
					'feature' => $info,
					'path'    => $request->path(),
				)
			);
		}

		$title = $info['title'] ?? 'Este recurso';

		// Recurso de extensão de terceiros: "faz parte da extensão X" (o do PRO e dos addons: "faz parte do X").
		if ( ! empty( $info['third_party'] ) ) {
			$name = (string) ( $info['product_name'] ?? '' );
			return Response::error(
				403,
				'' !== $name ? sprintf( '%s faz parte da extensão %s.', $title, $name ) : sprintf( '%s faz parte de uma extensão que não está ligada.', $title )
			);
		}

		return Response::error( 403, sprintf( '%s faz parte do %s.', $title, $info['product_name'] ?? 'DROPE Delivery PRO' ) );
	}

	private function log( \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[DROPE Delivery] ' . get_class( $e ) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() );
		}

		/**
		 * Erro inesperado no painel (para ferramentas de monitoramento).
		 *
		 * @param \Throwable $e
		 */
		do_action( 'drope_delivery_panel_exception', $e );
	}
}
