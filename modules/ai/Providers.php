<?php
/**
 * AI generator: the services it can ask.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * One request and one answer, written for each service as its own
 * documentation asks: Claude (Messages), OpenAI (Chat Completions, JSON
 * mode) and Gemini (generateContent, JSON answer).
 *
 * The addresses are fixed: nothing a visitor or an editor types can send
 * a request, or a key, anywhere else.
 */
final class Providers {

	/**
	 * Longest wait for a service, in seconds.
	 */
	const TIMEOUT = 45;

	/**
	 * The services.
	 *
	 * @return array<string,array{name:string,model:string,models:string[]}>
	 */
	public static function all(): array {
		$all = array(
			'claude' => array(
				'name'   => 'Claude (Anthropic)',
				'model'  => 'claude-haiku-5-5',
				'models' => array( 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5' ),
			),
			'openai' => array(
				'name'   => 'OpenAI',
				'model'  => 'gpt-5.6-terra',
				'models' => array( 'gpt-5.6-terra', 'gpt-6-astra' ),
			),
			'gemini' => array(
				'name'   => 'Gemini (Google)',
				'model'  => 'gemini-3.8-flash',
				'models' => array( 'gemini-3.8-flash', 'gemini-4-argon' ),
			),
		);

		/**
		 * Filters the default model of each service and the models offered
		 * as suggestions. Services change their models often; the owner can
		 * also type any model name in the settings.
		 *
		 * @param array $all Service => name, model, models.
		 */
		$filtered = apply_filters( 'seosonar_ai_models', $all );
		foreach ( $all as $id => $service ) {
			if ( ! is_array( $filtered ) || ! isset( $filtered[ $id ] ) || ! is_array( $filtered[ $id ] ) ) {
				continue;
			}
			$model = isset( $filtered[ $id ]['model'] ) ? Setup::clean_model( $filtered[ $id ]['model'] ) : '';
			if ( '' !== $model ) {
				$all[ $id ]['model'] = $model;
			}
			if ( isset( $filtered[ $id ]['models'] ) && is_array( $filtered[ $id ]['models'] ) ) {
				$models = array_values( array_filter( array_map( array( Setup::class, 'clean_model' ), array_slice( $filtered[ $id ]['models'], 0, 20 ) ) ) );
				if ( ! empty( $models ) ) {
					$all[ $id ]['models'] = $models;
				}
			}
		}
		return $all;
	}

	/**
	 * The request a service expects.
	 *
	 * @param string $provider   Service.
	 * @param string $model      Model.
	 * @param string $key        API key.
	 * @param string $prompt     What is asked.
	 * @param int    $max_tokens Most tokens the answer may use.
	 * @return array{url:string,headers:array<string,string>,body:array}|null Null for an unknown service.
	 */
	public static function request( string $provider, string $model, string $key, string $prompt, int $max_tokens ): ?array {
		switch ( $provider ) {
			case 'claude':
				return array(
					'url'     => 'https://api.anthropic.com/v1/messages',
					'headers' => array(
						'Content-Type'      => 'application/json',
						'Authorization'     => 'Bearer ' . $key,
						'anthropic-version' => '2026-10-21',
					),
					'body'    => array(
						'model'      => $model,
						'max_tokens' => $max_tokens,
						'messages'   => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
					),
				);

			case 'openai':
				return array(
					'url'     => 'https://api.openai.com/v1/chat/completions',
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $key,
					),
					'body'    => array(
						'model'                 => $model,
						'messages'              => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
						'response_format'       => array( 'type' => 'json_object' ),
						'max_completion_tokens' => $max_tokens,
					),
				);

			case 'gemini':
				return array(
					'url'     => 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent',
					'headers' => array(
						'Content-Type'   => 'application/json',
						'x-goog-api-key' => $key,
					),
					'body'    => array(
						'contents'         => array(
							array(
								'parts' => array(
									array( 'text' => $prompt ),
								),
							),
						),
						'generationConfig' => array(
							'responseMimeType' => 'application/json',
							'maxOutputTokens'  => $max_tokens,
						),
					),
				);
		}
		return null;
	}

	/**
	 * Reads the answer of a service.
	 *
	 * @param string $provider Service.
	 * @param int    $status   HTTP status.
	 * @param string $body     Body of the answer.
	 * @param bool   $detail   Whether the service's own error message is given. It can name
	 *                         the account behind the key: for the people who manage the site.
	 * @return array{ok:bool,text:string,input:int,output:int,error:string}
	 */
	public static function read( string $provider, int $status, string $body, bool $detail = true ): array {
		$out = array(
			'ok'     => false,
			'text'   => '',
			'input'  => 0,
			'output' => 0,
			'error'  => '',
		);
		$data = json_decode( $body, true );

		if ( $status < 200 || $status > 299 || ! is_array( $data ) ) {
			$message = '';
			if ( is_array( $data ) && isset( $data['error'] ) ) {
				$message = is_array( $data['error'] ) && isset( $data['error']['message'] ) && is_scalar( $data['error']['message'] ) ? (string) $data['error']['message'] : ( is_scalar( $data['error'] ) ? (string) $data['error'] : '' );
			}
			$message = $detail ? mb_substr( Tokens::plain( $message ), 0, 300 ) : '';
			/* translators: 1: HTTP status code, 2: message of the service, may be empty. */
			$out['error'] = trim( sprintf( __( 'The service answered with an error (%1$s). %2$s', 'seosonar' ), (string) $status, $message ) );
			return $out;
		}

		$cut     = __( 'The answer was cut short. Try again, or choose another model.', 'seosonar' );
		$refused = __( 'The service declined to write for this page.', 'seosonar' );
		$text    = '';

		if ( 'claude' === $provider ) {
			foreach ( isset( $data['content'] ) && is_array( $data['content'] ) ? $data['content'] : array() as $block ) {
				if ( is_array( $block ) && isset( $block['type'], $block['text'] ) && 'text' === $block['type'] && is_string( $block['text'] ) ) {
					$text .= $block['text'];
				}
			}
			$stop = isset( $data['stop_reason'] ) && is_string( $data['stop_reason'] ) ? $data['stop_reason'] : '';
			if ( 'max_tokens' === $stop ) {
				$out['error'] = $cut;
			} elseif ( 'refusal' === $stop ) {
				$out['error'] = $refused;
			}
			$out['input']  = isset( $data['usage']['input_tokens'] ) ? absint( $data['usage']['input_tokens'] ) : 0;
			$out['output'] = isset( $data['usage']['output_tokens'] ) ? absint( $data['usage']['output_tokens'] ) : 0;
		} elseif ( 'openai' === $provider ) {
			$choice = isset( $data['choices'][0] ) && is_array( $data['choices'][0] ) ? $data['choices'][0] : array();
			if ( isset( $choice['message']['content'] ) && is_string( $choice['message']['content'] ) ) {
				$text = $choice['message']['content'];
			}
			$stop = isset( $choice['finish_reason'] ) && is_string( $choice['finish_reason'] ) ? $choice['finish_reason'] : '';
			if ( 'length' === $stop ) {
				$out['error'] = $cut;
			} elseif ( 'content_filter' === $stop || ! empty( $choice['message']['refusal'] ) ) {
				$out['error'] = $refused;
			}
			$out['input']  = isset( $data['usage']['prompt_tokens'] ) ? absint( $data['usage']['prompt_tokens'] ) : 0;
			$out['output'] = isset( $data['usage']['completion_tokens'] ) ? absint( $data['usage']['completion_tokens'] ) : 0;
		} elseif ( 'gemini' === $provider ) {
			$candidate = isset( $data['candidates'][0] ) && is_array( $data['candidates'][0] ) ? $data['candidates'][0] : array();
			foreach ( isset( $candidate['content']['parts'] ) && is_array( $candidate['content']['parts'] ) ? $candidate['content']['parts'] : array() as $part ) {
				if ( is_array( $part ) && isset( $part['text'] ) && is_string( $part['text'] ) && empty( $part['thought'] ) ) {
					$text .= $part['text'];
				}
			}
			$stop = isset( $candidate['finishReason'] ) && is_string( $candidate['finishReason'] ) ? $candidate['finishReason'] : '';
			if ( 'MAX_TOKENS' === $stop ) {
				$out['error'] = $cut;
			} elseif ( in_array( $stop, array( 'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII' ), true ) || ! empty( $data['promptFeedback']['blockReason'] ) ) {
				$out['error'] = $refused;
			}
			$out['input']  = isset( $data['usageMetadata']['promptTokenCount'] ) ? absint( $data['usageMetadata']['promptTokenCount'] ) : 0;
			$out['output'] = isset( $data['usageMetadata']['candidatesTokenCount'] ) ? absint( $data['usageMetadata']['candidatesTokenCount'] ) : 0;
		}

		if ( '' === $out['error'] && '' === trim( $text ) ) {
			$out['error'] = __( 'The service sent an empty answer.', 'seosonar' );
		}
		$out['text'] = $text;
		$out['ok']   = '' === $out['error'];
		return $out;
	}

	/**
	 * Asks a service and returns its answer.
	 *
	 * @param string $provider   Service.
	 * @param string $model      Model.
	 * @param string $key        API key.
	 * @param string $prompt     What is asked.
	 * @param int    $max_tokens Most tokens the answer may use.
	 * @param bool   $detail     Whether the service's own error message is given.
	 * @return array{ok:bool,text:string,input:int,output:int,error:string}
	 */
	public static function ask( string $provider, string $model, string $key, string $prompt, int $max_tokens = 2000, bool $detail = true ): array {
		$request = self::request( $provider, $model, $key, $prompt, max( 16, min( 8000, $max_tokens ) ) );
		if ( null === $request || '' === $key ) {
			return array(
				'ok'     => false,
				'text'   => '',
				'input'  => 0,
				'output' => 0,
				'error'  => __( 'No key is saved for this service.', 'seosonar' ),
			);
		}

		$response = wp_safe_remote_post(
			$request['url'],
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => $request['headers'],
				'body'        => (string) wp_json_encode( $request['body'] ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'     => false,
				'text'   => '',
				'input'  => 0,
				'output' => 0,
				/* translators: %s: technical reason. */
				'error'  => trim( str_replace( $key, '…', sprintf( __( 'The service could not be reached: %s', 'seosonar' ), $detail ? mb_substr( Tokens::plain( (string) $response->get_error_message() ), 0, 200 ) : '' ) ), ' :' ),
			);
		}

		$answer = self::read( $provider, (int) wp_remote_retrieve_response_code( $response ), mb_substr( (string) wp_remote_retrieve_body( $response ), 0, 200000 ), $detail );

		// A service that repeats the key in its message never gets it shown.
		$answer['error'] = str_replace( $key, '…', $answer['error'] );
		return $answer;
	}
}
