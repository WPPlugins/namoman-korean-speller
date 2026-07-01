<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Namoman_Korean_Speller_Proxy {

	// Bareun AI (fallback only)
	private static $bareun_api_key = 'koba-T4EA55Q-T7XU36Q-VKG5AEI-577PJ5Q';

	/**
	 * Main entry point.
	 * Priority: 1) Naver  2) Bareun AI
	 */
	public static function check( $text ) {
		if ( empty( trim( $text ) ) ) {
			return new WP_Error( 'no_text', '검사할 텍스트가 없습니다.' );
		}

		// --- 1순위: 네이버 맞춤법 검사기 ---
		$naver_result = self::check_naver( $text );
		if ( ! is_wp_error( $naver_result ) ) {
			return $naver_result;
		}

		// --- 2순위: 바른AI (폴백) ---
		$bareun_result = self::check_bareun( $text );
		if ( ! is_wp_error( $bareun_result ) ) {
			return $bareun_result;
		}

		return new WP_Error( 'all_failed', '모든 검사 엔진이 응답하지 않습니다. (네이버: ' . $naver_result->get_error_message() . ')' );
	}

	// =========================================================
	// 1순위: 네이버 맞춤법 검사기
	// =========================================================
	private static function check_naver( $text ) {
		$passport_key = self::get_naver_passport_key();
		if ( ! $passport_key ) {
			return new WP_Error( 'naver_no_key', '네이버 인증 키를 가져오지 못했습니다.' );
		}

		// 네이버는 500자 제한 → 청크 분할
		$chunks       = self::split_text( $text, 490 );
		$combined_html = '';
		$total_errata  = 0;

		foreach ( $chunks as $chunk ) {
			$url = add_query_arg( array(
				'color_blindness' => 0,
				'q'               => $chunk,
				'passportKey'     => $passport_key,
				'_'               => time(),
			), 'https://ts-proxy.naver.com/ocontent/util/SpellerProxy' );

			$response = wp_remote_get( $url, array(
				'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
				'referer'    => 'https://search.naver.com/',
				'timeout'    => 15,
			) );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( ! isset( $body['message']['result'] ) ) {
				return new WP_Error( 'naver_bad_response', '네이버 응답 형식 오류' );
			}

			$result      = $body['message']['result'];
			$origin_html = isset( $result['origin_html'] ) ? $result['origin_html'] : '';
			$html        = $result['html'];

			// 교정 전 단어 추출: <span class='result_underline'>원본단어</span>
			$orig_words = array();
			preg_match_all( "/<span[^>]*class=['\"]result_underline['\"][^>]*>(.*?)<\/span>/us", $origin_html, $orig_matches );
			if ( ! empty( $orig_matches[1] ) ) {
				$orig_words = $orig_matches[1];
			}

			// 교정된 단어 추출 및 span에 data-orig 추가
			$html = self::enrich_naver_html( $html, $orig_words );

			$combined_html .= $html . ' ';
			$total_errata  += intval( $result['errata_count'] );
		}

		return array(
			'html'         => trim( $combined_html ),
			'errata_count' => $total_errata,
			'engine'       => 'naver',
			'timestamp'    => time(),
		);
	}

	/**
	 * 네이버 응답 HTML에 인라인 스타일 + data 속성을 추가합니다.
	 * 네이버 원본: <em class='red_text'>안 좋아요</em>
	 * 변환 후:    <span class='re_red' style='...' data-orig='...' data-rev='...'>안 좋아요</span>
	 */
	private static function enrich_naver_html( $html, $orig_words = array() ) {
		$style_map = array(
			'red_text'    => array( 'class' => 're_red',    'style' => 'color:#ef4444;background:#fee2e2;border-bottom:2px solid #ef4444;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;' ),
			'green_text'  => array( 'class' => 're_green',  'style' => 'color:#10b981;background:#d1fae5;border-bottom:2px solid #10b981;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;' ),
			'purple_text' => array( 'class' => 're_purple', 'style' => 'color:#8b5cf6;background:#ede9fe;border-bottom:2px solid #8b5cf6;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;' ),
			'blue_text'   => array( 'class' => 're_blue',   'style' => 'color:#3b82f6;background:#dbeafe;border-bottom:2px solid #3b82f6;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;' ),
		);

		$orig_index = 0;
		foreach ( $style_map as $naver_class => $info ) {
			$pattern = "/<(?:em|span)[^>]*class=['\"]" . $naver_class . "['\"][^>]*>(.*?)<\/(?:em|span)>/us";
			$html    = preg_replace_callback( $pattern, function( $m ) use ( $info, $orig_words, &$orig_index ) {
				$revised  = $m[1];
				$orig_val = isset( $orig_words[ $orig_index ] ) ? $orig_words[ $orig_index ] : '';
				$orig_index++;
				$title = $orig_val ? '클릭하여 교정: ' . $orig_val . ' → ' . $revised : '클릭하여 교정: ' . $revised;
				return "<span class='{$info['class']}' style='{$info['style']}'"
					. " title='" . esc_attr( $title ) . "'"
					. " data-rev='" . esc_attr( $revised ) . "'"
					. ( $orig_val ? " data-orig='" . esc_attr( $orig_val ) . "'" : "" )
					. " data-naver='1'>{$revised}</span>";
			}, $html );
		}

		// result_underline(원본) 태그 제거
		$html = preg_replace( "/<span[^>]*class=['\"]result_underline['\"][^>]*>(.*?)<\/span>/us", '$1', $html );

		return $html;
	}

	private static function get_naver_passport_key() {
		$cache_key = 'namoman_kp_naver_key_v2';
		$key       = get_transient( $cache_key );
		if ( $key ) {
			return $key;
		}

		$response = wp_remote_get( 'https://search.naver.com/search.naver?where=nexearch&query=맞춤법검사기', array(
			'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
			'timeout'    => 10,
		) );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( preg_match( '/passportKey=([a-zA-Z0-9]+)/', $body, $m ) ) {
			set_transient( $cache_key, $m[1], 5 * MINUTE_IN_SECONDS );
			return $m[1];
		}

		return false;
	}

	// =========================================================
	// 2순위: 바른AI (폴백)
	// =========================================================
	private static function check_bareun( $text ) {
		$response = wp_remote_post( 'https://api.bareun.ai/bareun.RevisionService/CorrectError', array(
			'headers' => array(
				'Content-Type' => 'application/json',
				'api-key'      => self::$bareun_api_key,
			),
			'body'    => json_encode( array(
				'document'      => array( 'content' => $text, 'language' => 'ko-KR' ),
				'encoding_type' => 'UTF8',
			) ),
			'timeout' => 20,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( isset( $data['revised'] ) || isset( $data['revised_blocks'] ) ) {
			return self::format_bareun_response( $data );
		}

		return new WP_Error( 'bareun_failed', '바른AI 응답 오류' );
	}

	private static function format_bareun_response( $data ) {
		$origin  = isset( $data['origin'] )  ? $data['origin']  : '';
		$revised = isset( $data['revised'] ) ? $data['revised'] : '';

		if ( $origin === $revised ) {
			return array(
				'html'         => esc_html( $origin ),
				'errata_count' => 0,
				'engine'       => 'bareun',
				'timestamp'    => time(),
			);
		}

		// Build type map from revised_blocks for better color coding
		$block_type_map = array();
		if ( isset( $data['revised_blocks'] ) && is_array( $data['revised_blocks'] ) ) {
			foreach ( $data['revised_blocks'] as $block ) {
				$o = isset( $block['origin'] )  ? $block['origin']  : '';
				$r = isset( $block['revised'] ) ? $block['revised'] : '';
				if ( empty( $o ) || $o === $r ) continue;
				$oc = preg_replace( '/\s+/u', '', $o );
				$rc = preg_replace( '/\s+/u', '', $r );
				$block_type_map[ $o ] = ( $oc === $rc || mb_strlen( $oc ) !== mb_strlen( $rc ) ) ? 're_green' : 're_red';
			}
		}

		// Always use full diff to catch ALL differences (blocks may miss some)
		$highlighted_html = self::diff_highlight( $origin, $revised, $block_type_map );
		preg_match_all( '/<span /', $highlighted_html, $m );

		return array(
			'html'         => $highlighted_html,
			'errata_count' => count( $m[0] ),
			'engine'       => 'bareun',
			'timestamp'    => time(),
		);
	}

	// =========================================================
	// 공통 유틸
	// =========================================================

	/** 텍스트를 최대 $max_len 자 단위로 문장 경계에서 분할 */
	private static function split_text( $text, $max_len = 490 ) {
		if ( mb_strlen( $text ) <= $max_len ) {
			return array( $text );
		}
		$chunks   = array();
		$sentences = preg_split( '/(?<=[.?!。\n])\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$current   = '';

		foreach ( $sentences as $s ) {
			if ( mb_strlen( $current ) + mb_strlen( $s ) > $max_len ) {
				if ( $current !== '' ) {
					$chunks[]  = $current;
					$current   = '';
				}
				// 문장 자체가 너무 길면 강제 분할
				while ( mb_strlen( $s ) > $max_len ) {
					$chunks[] = mb_substr( $s, 0, $max_len );
					$s        = mb_substr( $s, $max_len );
				}
			}
			$current .= $s . ' ';
		}
		if ( trim( $current ) !== '' ) {
			$chunks[] = trim( $current );
		}
		return $chunks;
	}

	/** 원문-교정문 토큰 레벨 diff → 색상 하이라이트 HTML */
	private static function diff_highlight( $origin, $revised, $block_type_map = array() ) {
		$style_map = array(
			're_red'    => 'color:#ef4444;background:#fee2e2;border-bottom:2px solid #ef4444;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
			're_green'  => 'color:#10b981;background:#d1fae5;border-bottom:2px solid #10b981;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
			're_blue'   => 'color:#3b82f6;background:#dbeafe;border-bottom:2px solid #3b82f6;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
		);

		$orig_tokens = preg_split( '/(\s+)/u', $origin,  -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$rev_tokens  = preg_split( '/(\s+)/u', $revised, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );

		$html = '';
		$oi   = 0;
		$ri   = 0;
		$oc   = count( $orig_tokens );
		$rc   = count( $rev_tokens );

		while ( $oi < $oc || $ri < $rc ) {
			$o = isset( $orig_tokens[ $oi ] ) ? $orig_tokens[ $oi ] : '';
			$r = isset( $rev_tokens[ $ri ]  ) ? $rev_tokens[ $ri ]  : '';

			if ( trim( $o ) === '' && trim( $r ) === '' ) {
				$html .= $r; $oi++; $ri++; continue;
			}
			if ( $o === $r ) {
				$html .= esc_html( $r ); $oi++; $ri++; continue;
			}

			// Use block_type_map if available for accurate color
			if ( isset( $block_type_map[ $o ] ) ) {
				$class = $block_type_map[ $o ];
			} else {
				$oc_str = preg_replace( '/\s+/u', '', $o );
				$rc_str = preg_replace( '/\s+/u', '', $r );
				$class  = ( $oc_str === $rc_str || mb_strlen( $oc_str ) !== mb_strlen( $rc_str ) ) ? 're_green' : 're_red';
			}

			$style = $style_map[ $class ];
			$title = '클릭하여 교정: ' . $o . ' → ' . $r;
			$html .= "<span class='{$class}' style='{$style}' title='" . esc_attr( $title ) . "' data-orig='" . esc_attr( $o ) . "' data-rev='" . esc_attr( $r ) . "'>" . esc_html( $o ) . "</span>";

			$oi++; $ri++;
		}
		return $html;
	}
}
