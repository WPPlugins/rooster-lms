/**
 * Editor registration (the server renders the block).
 */
import register from '../shared/register';
import metadata from './block.json';
import Edit from './edit';

register( metadata, Edit );
