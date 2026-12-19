<?php

/*-------------------------------------------*/
/* ブロック
/*-------------------------------------------*/
function add_block_eta() {
	wp_enqueue_script(
		'eta_block-script', 
		get_template_directory_uri() . '/js/eta_block.js', 
		array( 'wp-blocks', 'wp-element') 
	);
}
add_action( 'enqueue_block_editor_assets', 'add_block_eta' );

/*-------------------------------------------*/
/* 打刻履歴
/*-------------------------------------------*/
function add_block_eta_view() {
	wp_enqueue_script(
		'eta_view_block-script', 
		get_template_directory_uri() . '/js/eta_view_block.js', 
		array( 'wp-blocks', 'wp-element') 
	);
}
add_action( 'enqueue_block_editor_assets', 'add_block_eta_view' );

/*-------------------------------------------*/
/* 打刻処理
/*-------------------------------------------*/
if ( ! function_exists( 'stamping_time' ) ){
	function stamping_time() {
		$user	 = wp_get_current_user();
		list( $mes, $txt )= explode( '||', $_POST['mes'] );
		$post_id = url_to_postid( $mes );
		$title   = get_the_title( $post_id );
		$now_timestamp = wp_date( 'Y-m-d H:i' );
		list( $ymd, $array ) = business_dates( $user->ID, $post_id, $txt );
		update_user_meta( $user->ID , 'stamp_' . $ymd , $array );
		if( $txt != '' ){
			$commentdata = array(
				'comment_author'       => $user->display_name, 
				'comment_author_email' => $user->user_email,
				'comment_content'      => $txt,
				'comment_date'         => $now_timestamp,
				'comment_type'         => 'comment',
				'comment_post_ID'      => $post_id,
				'user_id'              => $user->ID
			);
			wp_new_comment( $commentdata );
		}
		$msg	 = $now_timestamp . " に " . $title . ' で打刻しました。';
		echo $msg;
		die();
	}
	add_action( 'wp_ajax_stamping_time', 'stamping_time' );
	//add_action( 'wp_ajax_nopriv_stamping_time', 'stamping_time' );
}

/*-------------------------------------------*/
/* 直前の打刻表示
/*-------------------------------------------*/
if ( ! function_exists( 'stamplist_view' ) ){
	function stamplist_view() {
		global $wpdb;
		$user = wp_get_current_user();
		$lists = $wpdb->get_results(
			$wpdb->prepare( 
				"SELECT meta_key, meta_value FROM $wpdb->usermeta 
				WHERE user_id = %s AND meta_key LIKE %s ORDER BY umeta_id DESC LIMIT 1 OFFSET 0", 
				$user->ID, 'stamp%' ), 'ARRAY_A' );
		$table = '<table>';
		foreach($lists as $list) {
			$ans = unserialize( $list['meta_value'] );
			foreach($ans as $an) {
				$tbl0 = '<tr>';
				$tbl0 .= '<td class="m19">' . get_the_title( $an[0] ) . '</td>';
				$tbl0 .= '<td>' . $an[1] . '</td>';
				$tbl0 .= '</tr>';
			}
		}
		$table .= $tbl0;
		$table .= '</table>';
		echo $table;
		die();
	}
	add_action( 'wp_ajax_stamplist_view', 'stamplist_view' );
}

/*-------------------------------------------*/
/* 時刻の形の確認
/*-------------------------------------------*/
if ( ! function_exists( 'is_stamp_time' ) ){
	/**
	 * 打刻として保存できる時刻（HH:MM）かを判定する。
	 *
	 * @param mixed $time 確かめる値。
	 * @return bool 00:00〜23:59 の形なら true。
	 */
	function is_stamp_time( $time ) {
		return is_string( $time ) && 1 === preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time );
	}
}

/*-------------------------------------------*/
/* 打刻を管理してよい人かの確認
/*-------------------------------------------*/
if ( ! function_exists( 'check_stamp_manager' ) ){
	/**
	 * 打刻の集計画面を開ける人が、管理画面から送ったものでなければ、ここで処理を終える。
	 *
	 * @return void
	 */
	function check_stamp_manager() {
		if ( ! current_user_can( 'edit_pages' ) || ! check_ajax_referer( 'dailystamp-nonce-key', 'nonce', false ) ) {
			wp_die( '打刻を変更する権限がないか、画面の有効期限が切れています。', '', array( 'response' => 403 ) );
		}
	}
}

/*-------------------------------------------*/
/* 手で入れた時刻の日時
/*-------------------------------------------*/
if ( ! function_exists( 'manual_stamp_datetime' ) ){
	/**
	 * 営業日付と時刻から、打刻として保存する日時を返す。締めの時刻より前は翌日として扱う。
	 *
	 * @param string $day          営業日付（YYYY-MM-DD）。
	 * @param string $time         時刻（HH:MM）。
	 * @param string $closing_time 締めの時刻（HH:MM）。
	 * @return string 日時（YYYY-MM-DD HH:MM:SS）。
	 */
	function manual_stamp_datetime( $day, $time, $closing_time ) {
		if ( strtotime( $day . ' ' . $time ) < strtotime( $day . ' ' . $closing_time ) ) {
			$day = date( 'Y-m-d', strtotime( $day . ' +1 day' ) );
		}
		return $day . ' ' . $time . ':00';
	}
}

if ( ! function_exists( 'sort_stamps' ) ){
	/**
	 * 打刻を時刻の早い順に並べ替える。出勤と退勤は並び順で決まるため、保存の前に通す。
	 *
	 * @param array $stamps 1日分の打刻。
	 * @return array 並べ替えた打刻。
	 */
	function sort_stamps( $stamps ) {
		usort(
			$stamps,
			function ( $a, $b ) {
				return strtotime( $a[1] ) - strtotime( $b[1] );
			}
		);
		return $stamps;
	}
}

/*-------------------------------------------*/
/* 手動打刻追加
/*-------------------------------------------*/
if ( ! function_exists( 'custom_stamping_time' ) ){
	/**
	 * 集計画面の「追加」を受け取り、その日の打刻に1件足す。保存できないときは理由を返す。
	 *
	 * @return void
	 */
	function custom_stamping_time() {
		check_stamp_manager();
		list( $uid, $pid, $day, $time ) = array_pad( explode( '||', wp_unslash( $_POST['mes'] ) ), 4, '' );

		// 読めない内容を打刻として残さない
		if ( ! get_userdata( (int) $uid ) ) {
			wp_die( 'ユーザーを選んでください。', '', array( 'response' => 400 ) );
		}
		if ( ! get_post( (int) $pid ) || 0 === (int) $pid ) {
			wp_die( '勤務場所を選んでください。', '', array( 'response' => 400 ) );
		}
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $ymd ) || ! checkdate( (int) $ymd[2], (int) $ymd[3], (int) $ymd[1] ) ) {
			wp_die( '日付を入力してください。', '', array( 'response' => 400 ) );
		}
		if ( ! is_stamp_time( $time ) ) {
			wp_die( '時刻が正しくありません。', '', array( 'response' => 400 ) );
		}

		$options  = get_option( 'attend-setting', Attend_Admin::options_default() );
		$datetime = manual_stamp_datetime( $day, $time, $options['closing-time'] );
		$key      = 'stamp_' . str_replace( '-', '', $day );
		$stamps   = get_user_meta( (int) $uid, $key, true );
		$stamps   = is_array( $stamps ) ? $stamps : array();

		// ボタンの二度押しで同じ打刻が増えるのを防ぐ
		if ( in_array( $datetime, array_column( $stamps, 1 ), true ) ) {
			wp_die( 'この日には、同じ時刻の打刻がすでにあります。', '', array( 'response' => 409 ) );
		}
		// 上限を超えた分は集計画面に並ばないため、足さずに知らせる
		if ( count( $stamps ) >= (int) $options['upper-limit'] ) {
			wp_die( 'この日の打刻は、すでに上限の件数まで入っています。一覧の「表示」から直してください。', '', array( 'response' => 409 ) );
		}

		// すでにある打刻に足して保存する
		$stamps[] = array( $pid, $datetime, $_SERVER['REMOTE_ADDR'], '手動追加' );
		update_user_meta( (int) $uid, $key, wp_slash( sort_stamps( $stamps ) ) );
		$user = wp_get_current_user();
		$log = array( wp_date( 'Y-m-d H:i' ), '手動追加', $user->ID, 'NEW', $key, '' );
		stamping_log( serialize( $log ) );
		die();
	}
	add_action( 'wp_ajax_custom_stamping_time', 'custom_stamping_time' );
}

/*-------------------------------------------*/
/* 手動打刻削除
/*-------------------------------------------*/
if ( ! function_exists( 'stamping_delete' ) ){
	function stamping_delete() {
		check_stamp_manager();
		$mes = $_POST['mes'];
		$pos = strpos( $mes, 'del-' );
		if( $pos !== false ) {
			$umid = str_replace( 'del-', '', $mes );
		}
		delete_user_stampid( $umid );
		die();
	}
	add_action( 'wp_ajax_stamping_delete', 'stamping_delete' );
}

if ( ! function_exists( 'delete_user_stampid' ) ){
	function delete_user_stampid($umetaid) {
		global $wpdb;
		$lists = $wpdb->get_results(
					$wpdb->prepare( 
						"SELECT meta_key, meta_value FROM $wpdb->usermeta WHERE umeta_id = %s", 
						$umetaid ), 'ARRAY_A' );
		// 権限の設定など、打刻以外のユーザー情報は消さない
		if ( empty( $lists ) || 0 !== strpos( $lists[0]['meta_key'], 'stamp_' ) ) {
			return;
		}
		$user = wp_get_current_user();
		$log = array( wp_date( 'Y-m-d H:i' ), '手動削除', $user->ID, $umetaid, $lists[0]['meta_key'], $lists[0]['meta_value'] );
		stamping_log( serialize( $log ) );
		$lists = $wpdb->get_results(
					$wpdb->prepare( 
						"DELETE FROM $wpdb->usermeta WHERE umeta_id = %s", 
						$umetaid ), 'ARRAY_A' );
	}
}

/*-------------------------------------------*/
/* 営業日付の判定
/*-------------------------------------------*/
if ( ! function_exists( 'business_dates' ) ){
	function business_dates( $user_id, $post_id, $txt ) {
		$options = get_option( 'attend-setting', Attend_Admin::options_default() );
		$lmt = $options['upper-limit'];
		$now = wp_date( 'Y-m-d H:i:s' );
		$stt = wp_date( 'Ymd' ) . ' ' . $options['start-time'] . ':00';
		$cls = wp_date( 'Ymd' ) . ' ' . $options['closing-time'] . ':00';
		if( strtotime($now) < strtotime($cls) ) {
			if( strtotime($now) > strtotime($stt) ) {	
				$ymd   = wp_date( 'Ymd', strtotime("-1 day") );
				$stamp = get_user_meta( $user_id , 'stamp_' . $ymd , true );
				$c = count($stamp);
				if($c!=0){
					if( $c % 2 == 0 ) {
						$ymd = wp_date( 'Ymd' );
					} else {
						$ymd = wp_date( 'Ymd', strtotime("-1 day") );
					}
				} else {
					$ymd = wp_date( 'Ymd' );
				}
			} else {
				$ymd = wp_date( 'Ymd', strtotime("-1 day") );
			}
		} else {
			$ymd = wp_date( 'Ymd' );
		}
		$array = business_date_stamp( $user_id, $ymd, $now, $lmt, $post_id, $txt );
		return array( $ymd, $array );
	}
}
if ( ! function_exists( 'business_date_stamp' ) ){
	function business_date_stamp( $user_id, $ymd, $now, $lmt, $post_id, $txt ) {
		$stamp = get_user_meta( $user_id , 'stamp_' . $ymd , true );
		if( $stamp ) {
			$cnt = count($stamp);
			if( $cnt == $lmt ) {
				$t = $lmt - 1;
				$stamp[$t] = array( $post_id, $now, $_SERVER['REMOTE_ADDR'], $txt );
			} else {
				$stamp[] = array( $post_id, $now, $_SERVER['REMOTE_ADDR'], $txt );
			}
			$array = $stamp;
		} else {
			$array[] = array( $post_id, $now, $_SERVER['REMOTE_ADDR'], $txt );
		}
		return $array;
	}
}

/*-------------------------------------------*/
/* 1日の勤務時間計算
/*-------------------------------------------*/
if ( ! function_exists( 'working_hours_1d' ) ){
	function working_hours_1d( $tmrry, $umetaid ){
		$value = unserialize( $tmrry );
		$c = count($value);
		if( $c % 2 == 0 ) {
			$options = get_option( 'attend-setting', Attend_Admin::options_default() );
			foreach($value as $val) {
				$timey[] = $val[1];
			}
			if( isset($timey) ) {
				$t = count($timey);
			} else {
				$t = 0;
			}
			$ans = '';
			switch( $options['rounding-of-time'] ){
				case 0:
					for($i = 0; $i < $t; $i = $i + 2) {
						$time1 = strtotime( $timey[$i] );
						$time2 = strtotime( $timey[$i + 1] );
						$diff = $time2 - $time1;
						$chks[] = intval($diff / 60 / 60) . ':' . substr('0' . ($diff / 60 % 60), -2);
					}
					if( isset($chks) ) {
						$ans = working_hhh_row( $chks, $umetaid );
					}
					break;
				case 1:
					for($i = 0; $i < $t; $i = $i + 2) {
						$x = substr(date('Y-m-d H:i', strtotime( $timey[$i].'+10 min' )), -1);
						if($x!=0) {
							$time1 = strtotime( substr(date('Y-m-d H:i', strtotime( $timey[$i].'+10 min' )), 0, 15) . '0:00' );
						} else {
							$time1 = strtotime( substr(date('Y-m-d H:i', strtotime( $timey[$i] )), 0, 15) . '0:00' );
						}
						$time2 = strtotime( substr(date('Y-m-d H:i', strtotime( $timey[$i + 1] )), 0, 15) . '0:00' );
						$diff = $time2 - $time1;
						$chks[] = intval($diff / 60 / 60) . ':' . substr('0' . ($diff / 60 % 60), -2);
					}
					if( isset($chks) ) {
						$ans = working_hhh_row( $chks, $umetaid );
					}
					break;
				case 2:
					for($i = 0; $i < $t; $i = $i + 2) {
						$S = intval(date( 'i', strtotime( $timey[$i] ) ));
						switch( $S ) {
							case $S > 0 && $S <= 14:
								$time1 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i] )), 0, 13) . ':15:00' );
								break;
							case $S >= 15 && $S <= 29:
								$time1 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i] )), 0, 13) . ':30:00' );
								break;
							case $S >= 30 && $S <= 44:
								$time1 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i] )), 0, 13) . ':45:00' );
								break;
							case $S >= 45 && $S <= 59:
							case $S == 0:
								$time1 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i].'+60 min' )), 0, 13) . ':00:00' );
								break;
						}
						$E = intval(date( 'i', strtotime( $timey[$i + 1] ) ));
						switch( $E ) {
							case $E == 0:
							case $E > 0 && $E <= 14:
								$time2 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i + 1] )), 0, 13) . ':00:00' );
								break;
							case $E >= 15 && $E <= 29:
								$time2 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i + 1] )), 0, 13) . ':15:00' );
								break;
							case $E >= 30 && $E <= 44:
								$time2 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i + 1] )), 0, 13) . ':30:00' );
								break;
							case $E >= 45 && $E <= 59:
								$time2 = strtotime( substr(date('Y-m-d H', strtotime( $timey[$i + 1] )), 0, 13) . ':45:00' );
								break;
						}
						$diff = $time2 - $time1;
						$chks[] = intval($diff / 60 / 60) . ':' . substr('0' . ($diff / 60 % 60), -2);
					}
					if( isset($chks) ) {
						$ans = working_hhh_row( $chks, $umetaid );
					}
					break;
			}
			return $ans;
		} else {
			return '要打刻修正';
		}
	}
}

/*-------------------------------------------*/
/* 時間の合計(行)
/*-------------------------------------------*/
if ( ! function_exists( 'working_hhh_row' ) ){
	function working_hhh_row( $chks, $umetaid ){
		$s = count($chks);
		if($s!=1) {
			$hh = 0;
			$mm = 0;
			foreach($chks as $chk) {
				$hh += intval(substr($chk, 0, 2));
				$mm += intval(substr($chk, -2));
			}
			if($mm >= 60) {
				$mh = floor($mm / 60);
				$hh = $hh + $mh;
				$mm = $mm % 60;
			}
			$ans = $hh . ':' . substr('0' . $mm, -2);
		} else {
			$ans = $chks[0];
		}
		return $ans;
	}
}

/*-------------------------------------------*/
/* 時間の合計(列)
/*-------------------------------------------*/
if ( ! function_exists( 'working_hhh_column' ) ){
	function working_hhh_column( $chks ){
		$s = count($chks);
		if($s!=1) {
			$hh = 0;
			$mm = 0;
			foreach($chks as $chk) {
				$hh += intval(substr($chk, 0, 2));
				$mm += intval(substr($chk, -2));
			}
			if($mm >= 60) {
				$mh = floor($mm / 60);
				$hh = $hh + $mh;
				$mm = $mm % 60;
			}
			$ans = $hh . ':' . substr('0' . $mm, -2);
		} else {
			$ans = $chks[0];
		}
		return $ans;
	}
}

/*-------------------------------------------*/
/* umeta_id ベースで更新
/*-------------------------------------------*/
if ( ! function_exists( 'update_user_stamp_id' ) ){
	/**
	 * 集計画面で開いた行の打刻を、行ごとに保存する。1つでも保存できない行があれば、どの行も変えない。
	 *
	 * @param array $array 送信内容。キーは「pli-行の番号-何件目」（勤務場所）と「apt-行の番号-何件目」（時刻）。
	 * @return bool 保存できたら true、保存しなかったら false。
	 */
	function update_user_stamp_id( $array ) {
		global $wpdb;
		$options = get_option( 'attend-setting', Attend_Admin::options_default() );

		// 複数の行を同時に開いて送ると全部が一緒に届くため、行ごとに分ける
		$rows = array();
		foreach ( $array as $key => $val ) {
			if ( preg_match( '/\A(pli|apt)-(\d+)-(\d+)\z/', $key, $parts ) ) {
				$rows[ $parts[2] ][ $parts[3] ][ $parts[1] ] = $val;
			}
		}
		if ( empty( $rows ) ) {
			return false;
		}

		// 途中まで書き換えないよう、全部の行を確かめてから保存する
		$updates = array();
		foreach ( $rows as $umetaid => $fields ) {
			$saved = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT user_id, meta_key, meta_value FROM $wpdb->usermeta WHERE umeta_id = %d",
					$umetaid ), 'ARRAY_A' );
			// 削除済みの行や、権限の設定など打刻以外のユーザー情報は書き換えない
			if ( ! $saved || ! preg_match( '/\Astamp_(\d{4})(\d{2})(\d{2})\z/', $saved['meta_key'], $ymd ) ) {
				return false;
			}
			$day    = $ymd[1] . '-' . $ymd[2] . '-' . $ymd[3];
			$stamps = array();
			foreach ( $fields as $field ) {
				$place = isset( $field['pli'] ) ? $field['pli'] : 0;
				$time  = isset( $field['apt'] ) ? $field['apt'] : '';
				if ( 0 == $place ) {
					continue;
				}
				if ( ! is_stamp_time( $time ) ) {
					return false;
				}
				$stamps[] = array( $place, manual_stamp_datetime( $day, $time, $options['closing-time'] ), $_SERVER['REMOTE_ADDR'], '手動更新' );
			}
			$updates[ $umetaid ] = array( $saved, sort_stamps( $stamps ) );
		}

		// 行ごとに保存し、直す前の内容を履歴に残す
		$user = wp_get_current_user();
		foreach ( $updates as $umetaid => $update ) {
			list( $saved, $stamps ) = $update;
			update_user_meta( $saved['user_id'], $saved['meta_key'], $stamps );
			stamping_log( serialize( array( wp_date( 'Y-m-d H:i' ), '手動更新', $user->ID, $umetaid, $saved['meta_key'], $saved['meta_value'] ) ) );
		}
		return true;
	}
}

/*-------------------------------------------*/
/* umeta_id から user_id を取得
/*-------------------------------------------*/
if ( ! function_exists( 'get_stamp_user_id' ) ){
	function get_stamp_user_id( $umetaid ) {
		global $wpdb;
		$udt = $wpdb->get_results(
			$wpdb->prepare( 
				"SELECT user_id FROM $wpdb->usermeta 
				WHERE umeta_id = %s ORDER BY %d ", 
				$umetaid, 1 ), 'ARRAY_A' );
		$uid = $udt[0]['user_id'];
		return $uid;
	}
}

/*-------------------------------------------*/
/* 今現在の所属を取得
/*-------------------------------------------*/
if ( ! function_exists( 'get_now_main_place' ) ){
	function get_now_main_place( $uid, $day ) {
		$my_place = get_user_meta( $uid, 'main_place', false );
		if ( is_array( $my_place ) ) {
			$c = count( $my_place );
			$chk = 0;
			if($c!=0) {
				foreach( $my_place as $place ) {
					foreach($place as $plc) {
						$val = unserialize( $plc );
						$diff = strtotime($day) - strtotime($val[0]);
						if($diff >= 0 || $chk == 0) {
							$my_place_id = $val[1];
							$chk++;
						}
					}
				}
			}
		} else {
			$my_place_id = 0;
		}
		$syozoku = get_the_title( $my_place_id );
		return $syozoku;
	}
}

/*-------------------------------------------*/
/* 勤務場所の選択肢の中身
/*-------------------------------------------*/
if ( ! function_exists( 'stamp_shop_list' ) ){
	function stamp_shop_list( $pid ) {
		$args = array(
			'post_type'      => 'post',
			'posts_per_page' => -1,
			'order'          => 'ASC',
			'orderby'        => 'title',
		);
		$place_posts = get_posts( $args );
		$plc_htm = '';
		if ( $place_posts ) {
			foreach ( $place_posts as $key => $post ) {
				if( $post->ID == $pid ) {
					$flag = ' selected';
				} else {
					$flag = '';
				}
				$plc_htm .= '<option value="' . $post->ID . '"' . $flag . '>' . $post->post_title . '</option>';
			}
			$plc_htm1 = '<option value="0">--</option>' . $plc_htm;
			$plc_htm2 = '<option value="0">全体</option>' . $plc_htm;
		} else {
			$plc_htm1 = '<option value="0">登録なし</option>';
			$plc_htm2 = '<option value="0">勤務場所が登録されていません</option>';
		}
		return array( $plc_htm1, $plc_htm2 );
	}
}

/*-------------------------------------------*/
/* ユーザーリストの選択肢の中身
/*-------------------------------------------*/
if ( ! function_exists( 'stamp_users_list' ) ){
	function stamp_users_list( $uid ) {
		$args = array(
			'role__in' => array( 'administrator', 'ea_jinji', 'ea_itaku', 'ea_user' ), 
			'orderby'  => 'ID',
			'order'    => 'ASC', 
		);
		$stamp_users = get_users( $args );
		$uid_htm = '';
		$uid_html = '';
		if ( $stamp_users ) {
			foreach ( $stamp_users as $key => $usr ) {
				if( $usr->ID == $uid ) {
					$flag = ' selected';
				} else {
					$flag = '';
				}
				$uid_htm .= '<option value="' . $usr->ID . '"' . $flag . '>' . $usr->display_name . '</option>';
			}
			$uid_htm  = '<option value="0">--</option>' . $uid_htm;
		} else {
			$uid_htm = '<option value="0">登録なし</option>';
			$uid_html = '<option value="0">ユーザーが登録されていません</option>';
		}
		return array( $uid_htm, $uid_html );
	}
}

/*-------------------------------------------*/
/* ヘッダーCSS出力
/*-------------------------------------------*/
if ( ! function_exists( 'header_css_html' ) ){
	function header_css_html() {
		$header_html = <<< EOF
		<style type="text/css">
		.rt { text-align: right; }
		.bill-list-table{
		border-collapse: separate;
		border-spacing: 0px;
		border-top: 1px solid #ccc;
		border-left: 1px solid #ccc;
		}
		.bill-list-table th{
		padding: 4px;
		text-align: left;
		vertical-align: top;
		color: #444;
		background-color: #ccc;
		border-top: 1px solid #fff;
		border-left: 1px solid #fff;
		border-right: 1px solid #ccc;
		border-bottom: 1px solid #ccc;
		}
		.bill-list-table td{
		padding: 4px;
		background-color: #fafafa;
		border-right: 1px solid #ccc;
		border-bottom: 1px solid #ccc;
		}
		.bill-list-table tr:nth-child(even) td{
		background-color: #f0f0f3;
		}
		.ml10 {margin-left: 10px!important;}
		</style>
		EOF;
		return $header_html;
	}
}

/*-------------------------------------------*/
/* エクセル出力
/*-------------------------------------------*/
if ( ! function_exists( 'footer_xlsx_html' ) ){
	function footer_xlsx_html( $wid, $fname ) {
		$footer_html = '<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.9.10/xlsx.full.min.js"></script>';
		$footer_html .= '<script src="https://cdnjs.cloudflare.com/ajax/libs/FileSaver.js/1.3.3/FileSaver.min.js"></script>';
		$footer_html .= <<< EOF
		<script>
		document.getElementById("dl-xlsx").addEventListener("click", function () {
		var wopts = {
			bookType: "xlsx",
			bookSST: false,
			type: "binary"
		};

		var workbook = {SheetNames: [], Sheets: {}};

		document.querySelectorAll("table.table-to-export").forEach(function (currentValue, index) {
			// sheet_to_workbook()の実装を参考に記述
			var n = currentValue.getAttribute("data-sheet-name");
			if (!n) {
			n = "Sheet" + index;
			}
			workbook.SheetNames.push(n);
			workbook.Sheets[n] = XLSX.utils.table_to_sheet(currentValue, wopts);
			workbook["Sheets"][n]["!cols"] = {$wid};
		});

		var wbout = XLSX.write(workbook, wopts);

		function s2ab(s) {
			var buf = new ArrayBuffer(s.length);
			var view = new Uint8Array(buf);
			for (var i = 0; i != s.length; ++i) {
			view[i] = s.charCodeAt(i) & 0xFF;
			}
			return buf;
		}

		saveAs(new Blob([s2ab(wbout)], {type: "application/octet-stream"}), "{$fname}");
		}, false);
		</script>
		EOF;
		return $footer_html;
	}
}

/*-------------------------------------------*/
/* ログ登録
/*-------------------------------------------*/
if ( ! function_exists( 'stamping_log' ) ){
	function stamping_log( $log ) {
		$options = get_option( 'stamping-log' );
		if ( is_array($options) ) {
			$cnt = count( $options );
			if( $cnt >= 20 ) {
				$fruit = array_shift( $options );
			}
		} else {
			$options = array();
		}
		$options[] = $log;
		update_option( 'stamping-log', $options );
	}
}

?>