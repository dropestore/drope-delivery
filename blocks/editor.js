/**
 * Blocos do DROPE Delivery no editor do WordPress.
 *
 * Sem compilação: usa os globais wp.blocks, wp.element, wp.blockEditor,
 * wp.components e wp.serverSideRender. Os metadados (nome, atributos,
 * suportes) vêm dos block.json; aqui ficam só os controles e a prévia,
 * desenhada no servidor pelo mesmo código da loja.
 */
( function ( wp, data ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var be = wp.blockEditor;
	var c = wp.components;
	var SSR = wp.serverSideRender && ( wp.serverSideRender.ServerSideRender || wp.serverSideRender );
	var cfg = data || {};
	var BRAND = '#F86A00';

	/* ── Ícones (traço, 24×24) ─────────────────────────────────────────── */

	function svg( children ) {
		return el(
			'svg',
			{
				xmlns: 'http://www.w3.org/2000/svg',
				viewBox: '0 0 24 24',
				width: 24,
				height: 24,
				fill: 'none',
				stroke: 'currentColor',
				strokeWidth: 2,
				strokeLinecap: 'round',
				strokeLinejoin: 'round',
				'aria-hidden': true,
				focusable: false,
			},
			children
		);
	}

	var ICONS = {
		store: svg( [ el( 'path', { key: 1, d: 'M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z' } ), el( 'path', { key: 2, d: 'M3 6h18' } ), el( 'path', { key: 3, d: 'M16 10a4 4 0 0 1-8 0' } ) ] ),
		tracking: svg( [
			el( 'path', { key: 1, d: 'M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0' } ),
			el( 'circle', { key: 2, cx: 12, cy: 10, r: 3 } ),
		] ),
		categories: svg( [
			el( 'path', { key: 1, d: 'M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z' } ),
			el( 'circle', { key: 2, cx: 7.5, cy: 7.5, r: 0.5, fill: 'currentColor' } ),
		] ),
		products: svg( [
			el( 'rect', { key: 1, width: 7, height: 7, x: 3, y: 3, rx: 1 } ),
			el( 'rect', { key: 2, width: 7, height: 7, x: 14, y: 3, rx: 1 } ),
			el( 'rect', { key: 3, width: 7, height: 7, x: 14, y: 14, rx: 1 } ),
			el( 'rect', { key: 4, width: 7, height: 7, x: 3, y: 14, rx: 1 } ),
		] ),
		cart: svg( [
			el( 'circle', { key: 1, cx: 8, cy: 21, r: 1 } ),
			el( 'circle', { key: 2, cx: 19, cy: 21, r: 1 } ),
			el( 'path', { key: 3, d: 'M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12' } ),
		] ),
		status: svg( [ el( 'circle', { key: 1, cx: 12, cy: 12, r: 10 } ), el( 'path', { key: 2, d: 'm9 12 2 2 4-4' } ) ] ),
		hours: svg( [ el( 'circle', { key: 1, cx: 12, cy: 12, r: 10 } ), el( 'path', { key: 2, d: 'M12 6v6l4 2' } ) ] ),
	};

	/* ── Visual (variáveis CSS da loja) ────────────────────────────────── */

	function contrast( hex ) {
		var h = String( hex || '' ).replace( '#', '' );
		if ( h.length === 3 ) {
			h = h[ 0 ] + h[ 0 ] + h[ 1 ] + h[ 1 ] + h[ 2 ] + h[ 2 ];
		}
		if ( ! /^[0-9a-f]{6}$/i.test( h ) ) {
			return '#ffffff';
		}
		function ch( i ) {
			var v = parseInt( h.substr( i, 2 ), 16 ) / 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		}
		var lum = 0.2126 * ch( 0 ) + 0.7152 * ch( 2 ) + 0.0722 * ch( 4 );
		return 1.05 / ( lum + 0.05 ) >= ( lum + 0.05 ) / 0.0603 ? '#ffffff' : '#1a1a1a';
	}

	function styleVars( a ) {
		var style = {};
		if ( a.accentColor && /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test( a.accentColor ) ) {
			style[ '--dd-accent' ] = a.accentColor;
			style[ '--dd-accent-contrast' ] = contrast( a.accentColor );
		}
		if ( typeof a.radius === 'number' ) {
			style[ '--dd-radius' ] = Math.max( 0, Math.min( 48, a.radius ) ) + 'px';
		}
		return style;
	}

	/* ── Controles ─────────────────────────────────────────────────────── */

	var common = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

	function assign( target ) {
		for ( var i = 1; i < arguments.length; i++ ) {
			var src = arguments[ i ] || {};
			for ( var k in src ) {
				if ( Object.prototype.hasOwnProperty.call( src, k ) ) {
					target[ k ] = src[ k ];
				}
			}
		}
		return target;
	}

	function categoryOptions() {
		var list = [ { label: 'Todas as categorias', value: '' } ];
		( cfg.categories || [] ).forEach( function ( cat ) {
			list.push( { label: cat.name, value: String( cat.id ) } );
		} );
		return list;
	}

	function categoryControl( props, label ) {
		var a = props.attributes;
		var options = categoryOptions();
		var known = options.some( function ( o ) {
			return o.value === String( a.category || '' );
		} );
		if ( ! known ) {
			options.push( { label: 'Categoria não encontrada (' + a.category + ')', value: String( a.category ) } );
		}
		return el( c.SelectControl, assign( {}, common, {
			label: label,
			value: String( a.category || '' ),
			options: options,
			onChange: function ( v ) {
				props.setAttributes( { category: v } );
			},
			help: ( cfg.categories || [] ).length
				? null
				: el( 'span', null, 'Você ainda não tem categorias. ', el( c.ExternalLink, { href: cfg.menuUrl }, 'Criar categorias' ) ),
		} ) );
	}

	function lookPanel( props ) {
		var a = props.attributes;
		return el(
			c.PanelBody,
			{ title: 'Visual da loja', initialOpen: false },
			el( 'p', { className: 'dd-blocks-help' }, 'Por padrão vale a cor da loja (Configurações › Aparência). Mude aqui só para este bloco.' ),
			el( c.BaseControl, { label: 'Cor de destaque', id: 'dd-accent-' + props.clientId, __nextHasNoMarginBottom: true },
				el( c.ColorPalette, {
					value: a.accentColor || undefined,
					onChange: function ( v ) {
						props.setAttributes( { accentColor: v || undefined } );
					},
					disableCustomColors: false,
					clearable: true,
					enableAlpha: false,
				} )
			),
			el( c.RangeControl, assign( {}, common, {
				label: 'Arredondamento dos cantos (px)',
				value: typeof a.radius === 'number' ? a.radius : undefined,
				onChange: function ( v ) {
					props.setAttributes( { radius: typeof v === 'number' ? v : undefined } );
				},
				min: 0,
				max: 40,
				allowReset: true,
				resetFallbackValue: undefined,
			} ) ),
			el( c.ToggleControl, assign( {}, common, {
				label: 'Usar a fonte do tema',
				help: 'Desligado, a loja usa a fonte dela (a mesma do app).',
				checked: !! a.inheritFont,
				onChange: function ( v ) {
					props.setAttributes( { inheritFont: !! v } );
				},
			} ) )
		);
	}

	function helpPanel() {
		return el(
			c.PanelBody,
			{ title: 'Ajuda', initialOpen: false },
			el( 'p', { className: 'dd-blocks-help' }, 'A prévia mostra os dados de verdade da loja, sem os botões funcionando. Na página publicada tudo funciona.' ),
			cfg.pagesUrl ? el( c.ExternalLink, { href: cfg.pagesUrl }, 'Páginas da loja e outros blocos' ) : null
		);
	}

	/* ── Prévia ────────────────────────────────────────────────────────── */

	function Empty() {
		return el( c.Placeholder, {
			icon: ICONS.store,
			label: 'Nada para mostrar ainda',
			instructions: 'Quando houver produtos ou dados para esta parte da loja, eles aparecem aqui.',
			className: 'dd-blocks-placeholder',
		} );
	}

	function Failed() {
		return el( c.Placeholder, {
			icon: ICONS.store,
			label: 'Não foi possível carregar a prévia',
			instructions: 'Salve a página e confira o resultado no site. Se continuar, atualize o DROPE Delivery.',
			className: 'dd-blocks-placeholder',
		} );
	}

	function Loading( props ) {
		return el(
			'div',
			{ className: 'dd-blocks-loading' },
			props.children ? el( 'div', { className: 'dd-blocks-loading__previous' }, props.children ) : el( 'div', { className: 'dd-blocks-loading__box' } ),
			el( c.Spinner, null )
		);
	}

	function preview( name, attributes ) {
		if ( ! SSR ) {
			return el( Empty );
		}
		return el(
			c.Disabled,
			null,
			el( SSR, {
				block: name,
				attributes: attributes,
				skipBlockSupportAttributes: true,
				EmptyResponsePlaceholder: Empty,
				ErrorResponsePlaceholder: Failed,
				LoadingResponsePlaceholder: Loading,
			} )
		);
	}

	/* ── Blocos ────────────────────────────────────────────────────────── */

	function register( name, view, icon, controls, options ) {
		options = options || {};
		wp.blocks.registerBlockType( name, {
			icon: { src: icon, foreground: BRAND },
			edit: function ( props ) {
				var a = props.attributes;
				var cls = 'dd-embed dd-embed--' + view;
				if ( options.textAlign && a.textAlign ) {
					cls += ' has-text-align-' + a.textAlign;
				}
				if ( a.inheritFont ) {
					// Fonte do tema: regra na raiz da loja (blocks/editor.css), não variável.
					cls += ' dd-embed--theme-font';
				}
				if ( view === 'products' && a.columns > 0 ) {
					// Colunas escolhidas: mesma classe do site (View::columnsClass).
					cls += ' dd-embed-cols-' + Math.min( a.columns, cfg.columnsMax || 4 );
				}
				var blockProps = be.useBlockProps( { className: cls, style: styleVars( a ) } );

				return el(
					Fragment,
					null,
					options.textAlign && be.AlignmentControl
						? el(
								be.BlockControls,
								{ group: 'block' },
								el( be.AlignmentControl, {
									value: a.textAlign,
									onChange: function ( v ) {
										props.setAttributes( { textAlign: v } );
									},
								} )
						  )
						: null,
					el( be.InspectorControls, null, controls ? controls( props ) : null, lookPanel( props ), helpPanel() ),
					el( 'div', blockProps, preview( name, a ) )
				);
			},
			save: function () {
				return null;
			},
		} );
	}

	register( 'drope-delivery/store', 'app', ICONS.store, function ( props ) {
		var a = props.attributes;
		return el(
			c.PanelBody,
			{ title: 'Cardápio', initialOpen: true },
			categoryControl( props, 'Mostrar só uma categoria' ),
			el( c.ToggleControl, assign( {}, common, {
				label: 'Mostrar a busca',
				checked: a.search !== false,
				onChange: function ( v ) {
					props.setAttributes( { search: !! v } );
				},
			} ) ),
			el( c.ToggleControl, assign( {}, common, {
				label: 'Mostrar a barra de categorias',
				checked: a.showCategories !== false,
				onChange: function ( v ) {
					props.setAttributes( { showCategories: !! v } );
				},
			} ) )
		);
	} );

	register( 'drope-delivery/tracking', 'tracking', ICONS.tracking, function () {
		return el(
			c.PanelBody,
			{ title: 'Acompanhar pedido', initialOpen: true },
			el( 'p', { className: 'dd-blocks-help' }, 'O cliente chega aqui pelo link do pedido (na confirmação e no WhatsApp). Sem o link, a página avisa que não achou o pedido e mostra um botão para o cardápio.' )
		);
	} );

	register( 'drope-delivery/categories', 'categories', ICONS.categories, null );

	register( 'drope-delivery/products', 'products', ICONS.products, function ( props ) {
		var a = props.attributes;
		var max = cfg.limitMax || 48;
		var columns = [ { label: 'Padrão da loja', value: '0' } ];
		for ( var i = 1; i <= ( cfg.columnsMax || 4 ); i++ ) {
			columns.push( { label: i === 1 ? '1 coluna' : i + ' colunas', value: String( i ) } );
		}
		return el(
			c.PanelBody,
			{ title: 'Produtos', initialOpen: true },
			categoryControl( props, 'Categoria' ),
			el( c.ToggleControl, assign( {}, common, {
				label: 'Só produtos em destaque',
				checked: !! a.featured,
				onChange: function ( v ) {
					props.setAttributes( { featured: !! v } );
				},
			} ) ),
			el( c.RangeControl, assign( {}, common, {
				label: 'Quantidade',
				value: a.limit,
				onChange: function ( v ) {
					props.setAttributes( { limit: typeof v === 'number' ? Math.max( 1, Math.min( max, v ) ) : 8 } );
				},
				min: 1,
				max: max,
			} ) ),
			el( c.SelectControl, assign( {}, common, {
				label: 'Colunas',
				help: 'No computador. No celular ou num espaço estreito, ficam até 2.',
				value: String( a.columns || 0 ),
				options: columns,
				onChange: function ( v ) {
					props.setAttributes( { columns: parseInt( v, 10 ) || 0 } );
				},
			} ) )
		);
	} );

	register(
		'drope-delivery/cart-button',
		'cart-button',
		ICONS.cart,
		function ( props ) {
			return el(
				c.PanelBody,
				{ title: 'Botão', initialOpen: true },
				el( c.TextControl, assign( {}, common, {
					label: 'Texto do botão',
					value: props.attributes.label || '',
					placeholder: 'Sacola',
					maxLength: 60,
					onChange: function ( v ) {
						props.setAttributes( { label: v } );
					},
				} ) )
			);
		},
		{ textAlign: true }
	);

	register( 'drope-delivery/store-status', 'store-status', ICONS.status, null, { textAlign: true } );

	register( 'drope-delivery/hours', 'hours', ICONS.hours, null, { textAlign: true } );
} )( window.wp, window.DropeDeliveryBlocks );
