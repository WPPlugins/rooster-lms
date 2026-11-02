/**
 * Editor registration of the previous structure block (HC-PLAN 6: an alias of org-structure, hidden from the
 * inserter; the server renders the same markup and its style is the structure block's).
 */
import register from '../shared/register';
import orgEdit from '../shared/org-edit';
import metadata from './block.json';

register( metadata, orgEdit( metadata ) );
