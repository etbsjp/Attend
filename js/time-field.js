/**
 * 全角のままでも打てる時刻欄。日別打刻集計の画面で使う。
 */
var attendTimeField = ( function () {
	var MESSAGE = '時刻として読み取れません。1200 や 12:00 のように入力してください。';

	/**
	 * 打ち込まれた文字を時刻に整える。
	 *
	 * @param {string} raw 打ち込まれた文字（全角可）。
	 * @return {?string} HH:MM。空なら空文字、時刻として読めなければ null。
	 */
	function parse( raw ) {
		var text = raw.normalize( 'NFKC' ).replace( /\s/g, '' );
		if ( text === '' ) {
			return '';
		}
		var parts = text.match( /^(\d{1,2}):(\d{1,2})$/ ) || text.match( /^(\d{1,2})(\d{2})$/ );
		if ( ! parts || Number( parts[ 1 ] ) > 23 || Number( parts[ 2 ] ) > 59 ) {
			return null;
		}
		return parts[ 1 ].padStart( 2, '0' ) + ':' + parts[ 2 ].padStart( 2, '0' );
	}

	/**
	 * 欄の文字を時刻に整え、読めないときは送信できない状態にする。
	 *
	 * @param {HTMLInputElement} input 時刻の文字欄。
	 */
	function settle( input ) {
		var time = parse( input.value );
		if ( time !== null ) {
			input.value = time;
		}
		input.setCustomValidity( time === null ? MESSAGE : '' );
		input.setAttribute( 'aria-invalid', String( time === null ) );
	}

	/**
	 * 欄を整えたうえで、送信してよい時刻が入っているかを返す。だめなときは理由を表示する。
	 *
	 * @param {string} id 時刻の文字欄の id。
	 * @return {boolean} 送信してよければ true。
	 */
	function check( id ) {
		var input = document.getElementById( id );
		settle( input );
		if ( input.value === '' ) {
			input.setCustomValidity( '打刻時間を入力してください。' );
		}
		return input.reportValidity();
	}

	// 欄を離れたら時刻に整える
	document.addEventListener( 'focusout', function ( event ) {
		if ( event.target.matches( '.attend-time-text' ) ) {
			settle( event.target );
		}
	} );

	// 打ち直している間は、前のエラーを残さない
	document.addEventListener( 'input', function ( event ) {
		if ( event.target.matches( '.attend-time-text' ) ) {
			event.target.setCustomValidity( '' );
		}
	} );

	// Enter はそのまま送信になるため、先に整える（変換を確定する Enter は除く）
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Enter' && ! event.isComposing && event.target.matches( '.attend-time-text' ) ) {
			settle( event.target );
		}
	} );

	// 時計のボタンで、ブラウザ標準の時刻の一覧を開く
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.attend-time-open' );
		if ( ! button ) {
			return;
		}
		var field = button.closest( '.attend-time' );
		var picker = field.querySelector( '.attend-time-picker' );
		picker.value = parse( field.querySelector( '.attend-time-text' ).value ) || '';
		picker.showPicker();
	} );

	// 一覧で選んだ時刻を文字欄に入れる
	document.addEventListener( 'input', function ( event ) {
		if ( event.target.matches( '.attend-time-picker' ) && event.target.value ) {
			var input = event.target.closest( '.attend-time' ).querySelector( '.attend-time-text' );
			input.value = event.target.value;
			settle( input );
		}
	} );

	return { check: check, parse: parse };
} )();
