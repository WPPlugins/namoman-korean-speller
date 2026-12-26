<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Namoman_Korean_Speller_Proxy {

	/**
	 * Main entry point.
	 * Priority: 1) Naver  2) Bareun AI (if API key configured)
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

		// --- 2순위: 바른AI (폴백, 개인별 키 우선 → 사이트 전역 키) ---
		$user_id        = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$bareun_api_key = $user_id ? trim( (string) get_user_meta( $user_id, 'namoman_kp_bareun_api_key', true ) ) : '';
		if ( '' === $bareun_api_key ) {
			$bareun_api_key = trim( (string) get_option( 'namoman_kp_bareun_api_key', '' ) );
		}
		if ( '' === $bareun_api_key ) {
			return new WP_Error(
				'bareun_no_key',
				'네이버 검사기가 응답하지 않습니다 (' . $naver_result->get_error_message() . '). 바른AI 폴백을 사용하려면 [프로필] 또는 [설정 → Korean Speller]에서 개인/공용 API 키를 입력해 주세요.'
			);
		}

		$bareun_result = self::check_bareun( $text, $bareun_api_key );
		if ( ! is_wp_error( $bareun_result ) ) {
			return $bareun_result;
		}

		return new WP_Error(
			'all_failed',
			'모든 검사 엔진이 응답하지 않습니다. (네이버: ' . $naver_result->get_error_message() . ' / 바른AI: ' . $bareun_result->get_error_message() . ')'
		);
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
	private static function check_bareun( $text, $api_key ) {
		// 바른AI는 교정 항목이 많을 때 응답 시간이 길어질 수 있어 350자 단위로 분할
		$chunks        = self::split_text( $text, 350 );
		$combined_html = '';
		$total_errata  = 0;

		foreach ( $chunks as $chunk ) {
			$response = wp_remote_post( 'https://api.bareun.ai/bareun.RevisionService/CorrectError', array(
				'headers' => array(
					'Content-Type' => 'application/json',
					'api-key'      => $api_key,
				),
				'body'    => wp_json_encode( array(
					'document'      => array( 'content' => $chunk, 'language' => 'ko_KR' ),
					'encoding_type' => 'UTF8',
				) ),
				'timeout' => 30,
			) );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) || ( ! isset( $data['revised'] ) && ! isset( $data['revisedBlocks'] ) && ! isset( $data['revised_blocks'] ) ) ) {
				return new WP_Error( 'bareun_failed', '바른AI 응답 오류' );
			}

			$formatted      = self::format_bareun_response( $data );
			$combined_html .= ( $combined_html !== '' ? ' ' : '' ) . $formatted['html'];
			$total_errata  += $formatted['errata_count'];
		}

		return array(
			'html'         => $combined_html,
			'errata_count' => $total_errata,
			'engine'       => 'bareun',
			'timestamp'    => time(),
		);
	}

	/**
	 * 바른AI 응답(camelCase: revisedBlocks, tokensCount 등)을 하이라이트 HTML로 변환합니다.
	 */
	public static function format_bareun_response( $data ) {
		$origin  = isset( $data['origin'] ) ? (string) $data['origin'] : '';
		$revised = isset( $data['revised'] ) ? (string) $data['revised'] : '';
		$blocks  = $data['revisedBlocks'] ?? ( $data['revised_blocks'] ?? array() );

		if ( $origin === $revised || empty( $blocks ) || ! is_array( $blocks ) ) {
			return array(
				'html'         => esc_html( $origin ),
				'errata_count' => 0,
				'engine'       => 'bareun',
				'timestamp'    => time(),
			);
		}

		$errata_count     = 0;
		$highlighted_html = self::diff_highlight( $origin, $blocks, $errata_count );

		return array(
			'html'         => $highlighted_html,
			'errata_count' => $errata_count,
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

	/**
	 * 바른AI revisedBlocks의 UTF-8 바이트 오프셋(beginOffset, length) 및 category 기준으로
	 * 원문을 정확하게 치환·하이라이트합니다.
	 */
	public static function diff_highlight( $origin, $blocks, &$errata_count = 0 ) {
		$style_map = array(
			're_red'   => 'color:#ef4444;background:#fee2e2;border-bottom:2px solid #ef4444;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
			're_green' => 'color:#10b981;background:#d1fae5;border-bottom:2px solid #10b981;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
			're_blue'  => 'color:#3b82f6;background:#dbeafe;border-bottom:2px solid #3b82f6;font-weight:bold;padding:0 2px;border-radius:3px;cursor:pointer;',
		);

		// beginOffset 기준 오름차순 정렬
		usort( $blocks, function( $a, $b ) {
			$a_orig = isset( $a['origin'] ) && is_array( $a['origin'] ) ? $a['origin'] : array();
			$b_orig = isset( $b['origin'] ) && is_array( $b['origin'] ) ? $b['origin'] : array();
			$a_pos  = (int) ( $a_orig['beginOffset'] ?? $a_orig['begin_offset'] ?? PHP_INT_MAX );
			$b_pos  = (int) ( $b_orig['beginOffset'] ?? $b_orig['begin_offset'] ?? PHP_INT_MAX );
			return $a_pos <=> $b_pos;
		} );

		$html         = '';
		$cursor       = 0;
		$origin_bytes = strlen( $origin );
		$errata_count = 0;

		foreach ( $blocks as $block ) {
			if ( ! isset( $block['origin'] ) || ! is_array( $block['origin'] ) ) {
				continue;
			}

			$orig_obj = $block['origin'];
			$begin    = $orig_obj['beginOffset'] ?? $orig_obj['begin_offset'] ?? null;
			$length   = $orig_obj['length'] ?? null;

			if ( null === $begin || null === $length ) {
				continue;
			}

			$begin  = (int) $begin;
			$length = (int) $length;

			if ( $begin < $cursor || $begin > $origin_bytes || $length < 0 ) {
				continue;
			}
			if ( $begin + $length > $origin_bytes ) {
				$length = $origin_bytes - $begin;
			}

			$orig_slice = substr( $origin, $begin, $length );
			$orig_text  = isset( $orig_obj['content'] ) && $orig_obj['content'] !== '' ? (string) $orig_obj['content'] : $orig_slice;
			$rev_text   = isset( $block['revised'] ) ? (string) $block['revised'] : '';

			if ( $orig_text === $rev_text ) {
				continue;
			}

			// 직전 커서부터 현재 블록 시작 전까지의 원문 유지
			if ( $begin > $cursor ) {
				$html .= esc_html( substr( $origin, $cursor, $begin - $cursor ) );
			}

			$class = self::resolve_bareun_class( $block, $orig_text, $rev_text );
			$style = $style_map[ $class ];
			$title = '클릭하여 교정: ' . $orig_text . ' → ' . $rev_text;

			$html .= "<span class='{$class}' style='{$style}' title='" . esc_attr( $title ) . "' data-orig='" . esc_attr( $orig_text ) . "' data-rev='" . esc_attr( $rev_text ) . "'>" . esc_html( $orig_text ) . "</span>";

			$errata_count++;
			$cursor = $begin + $length;
		}

		if ( $cursor < $origin_bytes ) {
			$html .= esc_html( substr( $origin, $cursor ) );
		}

		return $html;
	}

	/** revisions[].category를 CSS 클래스(re_red/re_green/re_blue)로 매핑 */
	private static function resolve_bareun_class( $block, $orig_text, $rev_text ) {
		$revisions = isset( $block['revisions'] ) && is_array( $block['revisions'] ) ? $block['revisions'] : array();
		foreach ( $revisions as $rev ) {
			$category = strtoupper( (string) ( $rev['category'] ?? '' ) );
			if ( 'SPACING' === $category ) {
				return 're_green';
			}
			if ( 'TYPO' === $category || 'SPELLING' === $category ) {
				return 're_red';
			}
			if ( 'GRAMMAR' === $category || 'GRAMMER' === $category || 'STANDARD' === $category || 'WORD_CHOICE' === $category || '' !== $category ) {
				return 're_blue';
			}
		}

		$oc_str = preg_replace( '/\s+/u', '', $orig_text );
		$rc_str = preg_replace( '/\s+/u', '', $rev_text );
		return ( $oc_str === $rc_str ) ? 're_green' : 're_red';
	}
}
