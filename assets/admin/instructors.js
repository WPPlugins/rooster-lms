/**
 * The Instructors box of the course editor: add a person from the searchable field, change the order with the up and
 * down buttons, remove; the field names follow the order and the first instructor carries the Principal badge. The
 * list is saved with the course.
 */
( function () {
	'use strict';
	const box = document.querySelector( '[data-rl-instructors]' );
	if ( ! box || '1' !== box.dataset.editable ) {
		return;
	}
	const list = box.querySelector( '[data-rl-instructors-list]' );
	const template = box.querySelector( '[data-rl-instructors-template]' );
	const add = box.querySelector( '[data-rl-instructors-add]' );

	function renumber() {
		let principal = false;
		Array.from( list.children ).forEach( ( li, i ) => {
			li.querySelectorAll( '[name]' ).forEach( ( field ) => {
				field.name = field.name.replace(
					/\[(?:\d+|__i__)\]/,
					'[' + i + ']'
				);
			} );
			const role = li.querySelector( '[data-rl-role]' );
			const isTeacher = ! role || 'instructor' === role.value;
			const badge = li.querySelector( '[data-rl-principal]' );
			if ( badge ) {
				badge.hidden = principal || ! isTeacher;
			}
			principal = principal || isTeacher;
			const up = li.querySelector( '[data-rl-move="-1"]' );
			const down = li.querySelector( '[data-rl-move="1"]' );
			if ( up ) {
				up.disabled = 0 === i;
			}
			if ( down ) {
				down.disabled = i === list.children.length - 1;
			}
		} );
		const empty = box.querySelector( '[data-rl-instructors-empty]' );
		if ( empty ) {
			empty.hidden = list.children.length > 0;
		}
	}

	list.addEventListener( 'click', ( e ) => {
		const button = e.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		const li = button.closest( 'li' );
		if ( button.hasAttribute( 'data-rl-remove' ) ) {
			const next = li.nextElementSibling || li.previousElementSibling;
			li.remove();
			renumber();
			if ( next ) {
				next.querySelector( 'button' ).focus();
			} else if ( add ) {
				add.focus();
			}
			return;
		}
		const move = Number( button.dataset.rlMove || 0 );
		if ( move < 0 && li.previousElementSibling ) {
			list.insertBefore( li, li.previousElementSibling );
		} else if ( move > 0 && li.nextElementSibling ) {
			list.insertBefore( li.nextElementSibling, li );
		}
		renumber();
		button.focus();
	} );

	list.addEventListener( 'change', ( e ) => {
		if ( e.target.matches( '[data-rl-role]' ) ) {
			renumber();
		}
	} );

	if ( add && template ) {
		add.addEventListener( 'change', () => {
			const id = Number( add.value || 0 );
			if ( ! id || list.querySelector( 'li[data-user="' + id + '"]' ) ) {
				add.value = '';
				return;
			}
			const option = add.options[ add.selectedIndex ];
			const li = template.content.firstElementChild.cloneNode( true );
			li.dataset.user = String( id );
			li.querySelector( '[data-rl-user]' ).value = String( id );
			li.querySelector( '[data-rl-name]' ).textContent = option
				? option.textContent.trim()
				: String( id );
			const avatar = li.querySelector( '[data-rl-avatar]' );
			if ( avatar && option && option.dataset.avatar ) {
				avatar.src = option.dataset.avatar;
			} else if ( avatar ) {
				avatar.remove();
			}
			list.appendChild( li );
			add.value = '';
			add.dispatchEvent( new Event( 'rl:reset', { bubbles: true } ) );
			renumber();
		} );
	}

	renumber();
} )();
