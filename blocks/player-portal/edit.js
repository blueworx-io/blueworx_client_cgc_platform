( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'cgc/player-portal', {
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
						{ title: __( 'Words', 'cgc' ) },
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
				el( 'h2', null, attrs.heading ),
				el( 'p', null, attrs.intro ),
				el( 'p', null, __( 'The sign-up, team, payment and handicap forms appear here on the live page.', 'cgc' ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
