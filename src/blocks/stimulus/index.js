/**
 * Editor registration of the stimulus block (QT S8, N2): the quiz shows it with the questions after it; the block
 * itself renders nothing on the front end (Blocks\Render\Stimulus).
 */
import register from '../shared/register';
import metadata from './block.json';
import Edit from './edit';
import './editor.scss';

register( metadata, Edit );
