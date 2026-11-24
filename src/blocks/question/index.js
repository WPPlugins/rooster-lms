/**
 * Editor registration of the question block (editor only: the server renders nothing, M4-PLAN 6.1), the quiz editor's
 * store (rooster-lms/quiz-impact) and, on quiz posts only, the impact warning plugin (M4B-PLAN 10).
 */
import register from '../shared/register';
import '../shared/impact-store';
import metadata from './block.json';
import Edit from './edit';
import { startQuizImpact } from './impact';
import './editor.scss';
import './style.scss'; // The word bank's sheet (build/blocks/question/style-index.css), enqueued by Blocks\QuestionBank only.

register( metadata, Edit );
startQuizImpact();
