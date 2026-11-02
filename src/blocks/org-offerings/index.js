/**
 * Editor registration (the server renders the block). HC-1.1 e: the portal's Offerings list. No view module of its
 * own: the markup runs on the portal store (rooster-lms/org) that every org block's view module bundles; the render
 * callback enqueues one.
 */
import register from '../shared/register';
import orgEdit from '../shared/org-edit';
import metadata from './block.json';
import './style.scss';

register( metadata, orgEdit( metadata ) );
