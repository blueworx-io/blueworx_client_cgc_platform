( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'cgc/public-site', {
		edit: function ( props ) {
			var attrs = props.attributes;
			var blockProps = wp.blockEditor.useBlockProps();
			return el(
				'div',
				blockProps,
				el(
					wp.blockEditor.InspectorControls,
					null,
					el(
						wp.components.PanelBody,
						{ title: __( 'Public page', 'cgc' ) },
						el( wp.components.SelectControl, {
							label: __( 'Shows', 'cgc' ),
							value: attrs.view,
							options: [
								{ label: __( 'Landing page', 'cgc' ), value: 'landing' },
								{ label: __( 'Brackets', 'cgc' ), value: 'brackets' },
								{ label: __( 'Leaderboards', 'cgc' ), value: 'leaderboards' },
							],
							onChange: function ( value ) {
								props.setAttributes( { view: value } );
							},
						} ),
						el( wp.components.TextControl, {
							label: __( 'Heading', 'cgc' ),
							value: attrs.heading,
							onChange: function ( value ) {
								props.setAttributes( { heading: value } );
							},
						} ),
						el( wp.components.TextareaControl, {
							label: __( 'Introduction', 'cgc' ),
							value: attrs.intro,
							onChange: function ( value ) {
								props.setAttributes( { intro: value } );
							},
						} )
					)
				),
				el( 'p', null, __( 'CGC public site:', 'cgc' ) + ' ' + attrs.view ),
				el( 'p', null, __( 'The live brackets, leaderboards and entry button are drawn on the page when it is viewed.', 'cgc' ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
