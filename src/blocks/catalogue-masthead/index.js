/**
 * Editor registration (the server renders the block; the editor edits the site's masthead).
 */
import register from '../shared/register';
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

register( metadata, Edit );
