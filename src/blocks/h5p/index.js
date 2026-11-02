/**
 * Editor registration (the server renders the block through H5P\Player).
 */
import register from '../shared/register';
import metadata from './block.json';
import Edit from './edit';
import './editor.scss';

register( metadata, Edit );
