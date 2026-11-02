/**
 * Registers a dynamic block: the server renders it (save returns null).
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * @param {Object}   metadata block.json.
 * @param {Function} Edit     Editor component.
 */
export default function register( metadata, Edit ) {
	registerBlockType( metadata.name, {
		edit: Edit,
		save: () => null,
	} );
}
