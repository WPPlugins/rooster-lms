/**
 * Editor registration (the server renders the block; W2 mad).
 */
import register from '../shared/register';
import metadata from './block.json';
import Edit from './edit';

register( metadata, Edit );
