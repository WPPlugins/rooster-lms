/**
 * Editor registration (the server renders the block).
 */
import register from '../shared/register';
import orgEdit from '../shared/org-edit';
import metadata from './block.json';
import './style.scss';

register( metadata, orgEdit( metadata, true ) );
