<?php
/**
 * How easily the text of a page reads.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Light readability checks, worked out on the server like the SEO ones:
 * the length of sections, paragraphs and sentences, lists, repeated
 * sentence starts, and transition words in the languages that have a list.
 *
 * What needs the grammar of a language (passive voice, hard words) is
 * left out on purpose: done cheaply it gives wrong warnings.
 */
final class Readability {

	/**
	 * Below this many words there is too little text to judge.
	 */
	const MIN_WORDS = 50;

	/**
	 * Fewer sentences than this say nothing about transition words.
	 */
	const MIN_SENTENCES = 5;

	/**
	 * Languages whose grammar the passive-voice and reading-ease checks know.
	 */
	const GRAMMAR = array( 'en', 'fr' );

	/**
	 * The limits the checks compare against.
	 *
	 * @param Context $context The item.
	 * @return array{section:int,paragraph:int,sentence:int,long_share:int,transition_good:int,transition_fair:int,list:bool}
	 */
	public static function limits( Context $context ): array {
		$defaults = array(
			'section'         => 300, // Words of text under one subheading.
			'paragraph'       => 150, // Words of one paragraph.
			'sentence'        => 20,  // Words of one sentence.
			'long_share'      => 25,  // Percent of sentences allowed over that.
			'transition_good' => 30,  // Percent of sentences with a transition word: good from here.
			'transition_fair' => 20,  // To improve from here, a problem below.
			'list'            => false, // Whether the text is expected to hold a list.
		);

		/**
		 * Filters the limits of the readability checks.
		 *
		 * @param array   $limits  Limits.
		 * @param Context $context The item.
		 */
		$filtered = apply_filters( 'seosonar_readability_limits', $defaults, $context );
		$filtered = is_array( $filtered ) ? $filtered : array();

		$out = array();
		foreach ( $defaults as $key => $value ) {
			if ( 'list' === $key ) {
				$out[ $key ] = isset( $filtered[ $key ] ) ? (bool) $filtered[ $key ] : false;
				continue;
			}
			$given       = isset( $filtered[ $key ] ) && is_numeric( $filtered[ $key ] ) ? (int) $filtered[ $key ] : $value;
			$out[ $key ] = max( 1, min( 100000, $given ) );
		}
		return $out;
	}

	/**
	 * The readability checks of one item.
	 *
	 * @param Context $context The item, possibly with unsaved text.
	 * @return array<int,array{id:string,state:string,text:string}>
	 */
	public static function checks( Context $context ): array {
		$object = $context->object;
		if ( $object instanceof \WP_Post ) {
			$markup = strip_shortcodes( Content::html( $object ) );
		} elseif ( $object instanceof \WP_Term ) {
			$markup = (string) $object->description;
		} else {
			return array();
		}

		$has_list = false;
		$parts    = self::parts( Panel::without_code( mb_substr( $markup, 0, Panel::MAX_CONTENT ) ), $has_list );
		$limits   = self::limits( $context );

		$total = 0;
		foreach ( $parts as $part ) {
			if ( 'heading' !== $part['type'] ) {
				$total += $part['words'];
			}
		}
		if ( $total < self::MIN_WORDS ) {
			return array(
				array(
					'id'    => 'readability_text',
					'state' => 'warn',
					/* translators: %s: number of words. */
					'text'  => sprintf( _n( 'Not enough text yet to judge how it reads (%s word).', 'Not enough text yet to judge how it reads (%s words).', $total, 'seosonar' ), number_format_i18n( $total ) ),
				),
			);
		}

		$checks = array();

		// 1. Text between two subheadings.
		$long    = 0;
		$longest = 0;
		$run     = 0;
		$close   = static function () use ( &$run, &$long, &$longest, $limits ) {
			if ( $run > $limits['section'] ) {
				++$long;
			}
			$longest = max( $longest, $run );
			$run     = 0;
		};
		foreach ( $parts as $part ) {
			if ( 'heading' === $part['type'] ) {
				$close();
			} else {
				$run += $part['words'];
			}
		}
		$close();
		if ( 0 === $long ) {
			$state = 'good';
			/* translators: %s: number of words. */
			$text = sprintf( __( 'No part of the text runs longer than %s words without a subheading.', 'seosonar' ), number_format_i18n( $limits['section'] ) );
		} else {
			$state = $longest > 1.5 * $limits['section'] ? 'bad' : 'warn';
			$text  = sprintf(
				/* translators: 1: number of parts, 2: number of words. */
				_n( '%1$s part of the text runs longer than %2$s words without a subheading: add one.', '%1$s parts of the text run longer than %2$s words without a subheading: add some.', $long, 'seosonar' ),
				number_format_i18n( $long ),
				number_format_i18n( $limits['section'] )
			);
		}
		$checks[] = array(
			'id'    => 'subheading_distribution',
			'state' => $state,
			'text'  => $text,
		);

		// 2. Paragraphs.
		$long    = 0;
		$longest = 0;
		foreach ( $parts as $part ) {
			if ( 'paragraph' === $part['type'] ) {
				$longest = max( $longest, $part['words'] );
				if ( $part['words'] > $limits['paragraph'] ) {
					++$long;
				}
			}
		}
		if ( 0 === $long ) {
			$state = 'good';
			$text  = __( 'No paragraph is too long.', 'seosonar' );
		} else {
			$state = $longest > 2 * $limits['paragraph'] ? 'bad' : 'warn';
			$text  = sprintf(
				/* translators: 1: number of paragraphs, 2: number of words. */
				_n( '%1$s paragraph has more than %2$s words: split it.', '%1$s paragraphs have more than %2$s words: split them.', $long, 'seosonar' ),
				number_format_i18n( $long ),
				number_format_i18n( $limits['paragraph'] )
			);
		}
		$checks[] = array(
			'id'    => 'paragraph_length',
			'state' => $state,
			'text'  => $text,
		);

		// 3. Sentences.
		$sentences = array();
		foreach ( $parts as $part ) {
			if ( 'paragraph' === $part['type'] ) {
				foreach ( self::sentences( $part['text'] ) as $sentence ) {
					$sentences[] = $sentence;
					if ( count( $sentences ) >= 4000 ) {
						break 2;
					}
				}
			}
		}
		$count = count( $sentences );
		if ( $count > 0 ) {
			$long = 0;
			foreach ( $sentences as $sentence ) {
				if ( Panel::words( $sentence ) > $limits['sentence'] ) {
					++$long;
				}
			}
			$share = 100 * $long / $count;
			if ( $share <= $limits['long_share'] ) {
				$state = 'good';
				/* translators: 1: number of long sentences, 2: number of sentences, 3: number of words. */
				$text = __( 'Few sentences are long: %1$s of %2$s have more than %3$s words.', 'seosonar' );
			} else {
				$state = $share <= $limits['long_share'] + 10 ? 'warn' : 'bad';
				/* translators: 1: number of long sentences, 2: number of sentences, 3: number of words. */
				$text = __( 'Many sentences are long: %1$s of %2$s have more than %3$s words. Shorten some.', 'seosonar' );
			}
			$checks[] = array(
				'id'    => 'sentence_length',
				'state' => $state,
				'text'  => sprintf( $text, number_format_i18n( $long ), number_format_i18n( $count ), number_format_i18n( $limits['sentence'] ) ),
			);
		}

		// 4. A list, where one is expected.
		if ( $limits['list'] ) {
			$checks[] = array(
				'id'    => 'lists',
				'state' => $has_list ? 'good' : 'warn',
				'text'  => $has_list
					? __( 'The text has a list.', 'seosonar' )
					: __( 'The text has no list: features read faster as a list.', 'seosonar' ),
			);
		}

		// 5. Sentences in a row that start alike.
		if ( $count >= 3 ) {
			$language = self::language();
			$runs     = 0;
			$streak   = 1;
			$previous = '';
			foreach ( $sentences as $sentence ) {
				$start = self::start( $sentence, $language );
				if ( '' !== $start && $start === $previous ) {
					++$streak;
					if ( 3 === $streak ) {
						++$runs;
					}
				} else {
					$streak = 1;
				}
				$previous = $start;
			}
			$checks[] = array(
				'id'    => 'sentence_starts',
				'state' => 0 === $runs ? 'good' : 'warn',
				'text'  => 0 === $runs
					? __( 'The sentences start in varied ways.', 'seosonar' )
					/* translators: %s: number of runs of sentences. */
					: sprintf( _n( '%s run of three or more sentences starts with the same word: vary them.', '%s runs of three or more sentences start with the same word: vary them.', $runs, 'seosonar' ), number_format_i18n( $runs ) ),
			);
		}

		// 6. Transition words, in the languages that have a list.
		$words = self::transition_words( self::language() );
		if ( ! empty( $words ) && $count >= self::MIN_SENTENCES ) {
			$with = 0;
			foreach ( $sentences as $sentence ) {
				$plain = Panel::normalize( $sentence );
				foreach ( $words as $word ) {
					if ( false !== strpos( $plain, $word ) ) {
						++$with;
						break;
					}
				}
			}
			$share = 100 * $with / $count;
			if ( $share >= $limits['transition_good'] ) {
				$state = 'good';
				/* translators: 1: number of sentences with a transition word, 2: number of sentences. */
				$text = __( '%1$s of %2$s sentences have a transition word: the ideas are linked.', 'seosonar' );
			} else {
				$state = $share >= $limits['transition_fair'] ? 'warn' : 'bad';
				/* translators: 1: number of sentences with a transition word, 2: number of sentences. */
				$text = __( 'Only %1$s of %2$s sentences have a transition word (however, then, because): add some to link the ideas.', 'seosonar' );
			}
			$checks[] = array(
				'id'    => 'transition_words',
				'state' => $state,
				'text'  => sprintf( $text, number_format_i18n( $with ), number_format_i18n( $count ) ),
			);
		}

		// 7. The passive voice, in the languages whose forms are known.
		$language = self::language();
		if ( in_array( $language, self::GRAMMAR, true ) && $count >= self::MIN_SENTENCES ) {
			$passive = 0;
			foreach ( $sentences as $sentence ) {
				if ( self::passive( $sentence, $language ) ) {
					++$passive;
				}
			}
			$share = 100 * $passive / $count;
			if ( $share <= 10 ) {
				$state = 'good';
				/* translators: 1: number of sentences in the passive voice, 2: number of sentences. */
				$text = __( '%1$s of %2$s sentences use the passive voice: the text stays lively.', 'seosonar' );
			} else {
				$state = $share <= 15 ? 'warn' : 'bad';
				/* translators: 1: number of sentences in the passive voice, 2: number of sentences. */
				$text = __( '%1$s of %2$s sentences use the passive voice: write some in the active voice.', 'seosonar' );
			}
			$checks[] = array(
				'id'    => 'passive_voice',
				'state' => $state,
				'text'  => sprintf( $text, number_format_i18n( $passive ), number_format_i18n( $count ) ),
			);
		}

		// 8. Reading ease, where a formula for the language exists.
		if ( in_array( $language, self::GRAMMAR, true ) && $count >= self::MIN_SENTENCES ) {
			$tally = 0;
			$beats = 0;
			foreach ( $sentences as $sentence ) {
				foreach ( (array) preg_split( '/[^\p{L}]+/u', self::lower( $sentence ), -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
					++$tally;
					$beats += self::syllables( (string) $token, $language );
				}
			}
			if ( $tally > 0 ) {
				$per_sentence = $tally / $count;
				$per_word     = $beats / $tally;
				$ease         = 'fr' === $language
					? 207 - 1.015 * $per_sentence - 73.6 * $per_word
					: 206.835 - 1.015 * $per_sentence - 84.6 * $per_word;
				$ease         = (int) max( 0, min( 100, round( $ease ) ) );
				if ( $ease >= 60 ) {
					$state = 'good';
					/* translators: %s: reading-ease score out of 100. */
					$text = __( 'The text reads easily (reading ease %s/100).', 'seosonar' );
				} else {
					$state = $ease >= 50 ? 'warn' : 'bad';
					/* translators: %s: reading-ease score out of 100. */
					$text = __( 'The text is hard to read (reading ease %s/100): shorten sentences and words.', 'seosonar' );
				}
				$checks[] = array(
					'id'    => 'flesch_reading_ease',
					'state' => $state,
					'text'  => sprintf( $text, number_format_i18n( $ease ) ),
				);
			}
		}

		return $checks;
	}

	/**
	 * Cuts a text into its headings, list items and paragraphs, in one
	 * pass over its tags: the cost follows the length of the text even
	 * when it is badly closed.
	 *
	 * @param string $markup   Text with its markup.
	 * @param bool   $has_list Set to true when the text holds a list.
	 * @return array<int,array{type:string,text:string,words:int}>
	 */
	private static function parts( string $markup, bool &$has_list ): array {
		$parts  = array();
		$cursor = 0;
		$type   = 'paragraph';

		$flush = static function ( int $end ) use ( &$parts, &$cursor, &$type, $markup ) {
			if ( $end <= $cursor ) {
				return;
			}
			$raw    = substr( $markup, $cursor, $end - $cursor );
			$pieces = 'paragraph' === $type ? (array) preg_split( '/\R[ \t]*\R/', $raw ) : array( $raw );
			foreach ( $pieces as $piece ) {
				if ( '' === trim( (string) $piece ) ) {
					continue;
				}
				$text  = Tokens::plain( (string) $piece );
				$words = Panel::words( $text );
				if ( $words > 0 ) {
					$parts[] = array(
						'type'  => $type,
						'text'  => $text,
						'words' => $words,
					);
				}
			}
		};

		if ( preg_match_all( '#<(/?)(h[1-6]|p|li|ul|ol|dl|dt|dd|div|blockquote|table|tr|section|article|figure|figcaption|pre|hr)(?=[\s>/])[^<>]*>#i', $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $tags as $tag ) {
				$start = (int) $tag[0][1];
				$flush( $start );
				$cursor  = $start + strlen( $tag[0][0] );
				$name    = strtolower( $tag[2][0] );
				$closing = '/' === $tag[1][0];

				if ( 'h' === $name[0] && isset( $name[1] ) && ctype_digit( $name[1] ) ) {
					$type = $closing ? 'paragraph' : 'heading';
				} elseif ( in_array( $name, array( 'li', 'dt', 'dd' ), true ) ) {
					$type = $closing ? 'paragraph' : 'item';
				} else {
					if ( in_array( $name, array( 'ul', 'ol', 'dl' ), true ) ) {
						$has_list = true;
					}
					$type = 'paragraph';
				}
			}
		}
		$flush( strlen( $markup ) );

		return $parts;
	}

	/**
	 * The sentences of a paragraph.
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	private static function sentences( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/(?<=[.!?…。！？])["»”’)\]]*\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $sentence ) {
			if ( Panel::words( (string) $sentence ) > 0 ) {
				$out[] = (string) $sentence;
			}
		}
		return $out;
	}

	/**
	 * What a sentence starts with: its first word, or its first two when
	 * the first is an article ("The switch", "Le disjoncteur").
	 *
	 * @param string $sentence Sentence.
	 * @param string $language Two-letter language.
	 */
	private static function start( string $sentence, string $language ): string {
		$words = explode( ' ', trim( Panel::normalize( $sentence ) ), 3 );
		if ( '' === $words[0] ) {
			return '';
		}
		$articles = array(
			'en' => array( 'the', 'a', 'an' ),
			'fr' => array( 'le', 'la', 'les', 'l', 'un', 'une', 'des', 'du', 'de', 'd', 'ce', 'cet', 'cette', 'ces' ),
		);
		if ( isset( $articles[ $language ], $words[1] ) && in_array( $words[0], $articles[ $language ], true ) ) {
			return $words[0] . ' ' . $words[1];
		}
		return $words[0];
	}

	/**
	 * A string in lower case, accents kept (unlike normalize, which drops them).
	 *
	 * @param string $text Text.
	 */
	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Whether a French word is a past participle (its common endings and a
	 * few irregular ones): the second half of a passive, as in "est posé".
	 *
	 * @param string $word Lower-case word.
	 */
	private static function fr_participle( string $word ): bool {
		if ( mb_strlen( $word, 'UTF-8' ) < 4 ) {
			return false;
		}
		if ( 1 === preg_match( '/(é|ée|és|ées|ie|ies|us|ues|its|ite|ites)$/u', $word ) ) {
			return true;
		}
		static $irregular = array( 'fait', 'faite', 'faits', 'faites', 'dit', 'dite', 'dits', 'dites', 'écrit', 'écrite', 'écrits', 'écrites', 'ouvert', 'ouverte', 'ouverts', 'ouvertes', 'couvert', 'offert', 'vendu', 'vendue', 'vendus', 'vendues', 'perçu', 'reçu', 'conduit', 'construit', 'détruit', 'produit', 'traduit', 'interdit', 'permis', 'promis', 'compris', 'appris', 'surpris', 'remis', 'assis', 'acquis', 'inclus', 'exclus', 'résolu' );
		return in_array( $word, $irregular, true );
	}

	/**
	 * Whether a sentence is in the passive voice. A heuristic in the spirit of
	 * Yoast's: a form of "to be" (or "être") and then a past participle. In
	 * French the verbs that take "être" in the perfect (il est arrivé) are left
	 * out, so an ordinary past is not taken for a passive.
	 *
	 * @param string $sentence Sentence.
	 * @param string $language Two-letter language code.
	 */
	public static function passive( string $sentence, string $language ): bool {
		$tokens = (array) preg_split( '/[^\p{L}]+/u', self::lower( $sentence ), -1, PREG_SPLIT_NO_EMPTY );
		$count  = count( $tokens );
		if ( $count < 2 ) {
			return false;
		}

		if ( 'fr' === $language ) {
			$aux  = array( 'suis', 'es', 'est', 'sommes', 'êtes', 'etes', 'sont', 'étais', 'etais', 'était', 'etait', 'étions', 'etions', 'étiez', 'etiez', 'étaient', 'etaient', 'fus', 'fut', 'fûmes', 'fumes', 'furent', 'serai', 'seras', 'sera', 'serons', 'serez', 'seront', 'serais', 'serait', 'serions', 'seriez', 'seraient', 'soit', 'soient', 'sois', 'soyez', 'être', 'etre', 'été', 'ete', 'étant', 'etant' );
			$skip = array( 'allé', 'allée', 'allés', 'allées', 'venu', 'venue', 'venus', 'venues', 'arrivé', 'arrivée', 'arrivés', 'arrivées', 'parti', 'partie', 'partis', 'parties', 'entré', 'entrée', 'entrés', 'entrées', 'sorti', 'sortie', 'sortis', 'sorties', 'monté', 'montée', 'montés', 'montées', 'descendu', 'descendue', 'descendus', 'descendues', 'resté', 'restée', 'restés', 'restées', 'retourné', 'retournée', 'retournés', 'retournées', 'tombé', 'tombée', 'tombés', 'tombées', 'né', 'née', 'nés', 'nées', 'mort', 'morte', 'morts', 'mortes', 'devenu', 'devenue', 'devenus', 'devenues', 'revenu', 'revenue', 'revenus', 'revenues', 'passé', 'passée', 'passés', 'passées' );
			for ( $i = 0; $i < $count - 1; $i++ ) {
				if ( ! in_array( $tokens[ $i ], $aux, true ) ) {
					continue;
				}
				$last = min( $i + 2, $count - 1 );
				for ( $j = $i + 1; $j <= $last; $j++ ) {
					if ( in_array( $tokens[ $j ], $skip, true ) ) {
						break; // "être" perfect, not a passive.
					}
					if ( self::fr_participle( $tokens[ $j ] ) ) {
						return true;
					}
				}
			}
			return false;
		}

		$aux        = array( 'am', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'get', 'gets', 'got', 'gotten' );
		$irregular  = array( 'done', 'made', 'said', 'seen', 'taken', 'given', 'written', 'known', 'found', 'held', 'kept', 'built', 'sent', 'told', 'paid', 'met', 'set', 'shown', 'grown', 'drawn', 'born', 'broken', 'chosen', 'driven', 'eaten', 'fallen', 'forgotten', 'hidden', 'lost', 'meant', 'sold', 'spent', 'thrown', 'worn', 'caught', 'bought', 'brought', 'taught', 'sought' );
		for ( $i = 0; $i < $count - 1; $i++ ) {
			if ( ! in_array( $tokens[ $i ], $aux, true ) ) {
				continue;
			}
			$j = $i + 1;
			if ( $j < $count && 'ly' === substr( $tokens[ $j ], -2 ) ) {
				++$j; // An adverb between the auxiliary and the participle.
			}
			if ( $j < $count ) {
				$word = $tokens[ $j ];
				if ( in_array( $word, $irregular, true ) || ( strlen( $word ) >= 4 && 'ed' === substr( $word, -2 ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Syllables of a word, counted by its groups of vowels, roughly as the
	 * reading-ease formulas expect for the language.
	 *
	 * @param string $word     Lower-case word.
	 * @param string $language Two-letter language code.
	 */
	public static function syllables( string $word, string $language ): int {
		if ( 'fr' === $language ) {
			$groups = (int) preg_match_all( '/[aeiouyàâäéèêëïîôöùûü]+/u', $word );
			if ( $groups > 1 && 1 === preg_match( '/e$/u', $word ) ) {
				--$groups; // A silent "e" at the end.
			}
			return max( 1, $groups );
		}
		$groups = (int) preg_match_all( '/[aeiouy]+/', $word );
		if ( $groups > 1 && 'e' === substr( $word, -1 ) && 'le' !== substr( $word, -2 ) ) {
			--$groups; // A silent "e" at the end.
		}
		return max( 1, $groups );
	}

	/**
	 * Language the content is written in: the language of the site.
	 */
	public static function language(): string {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';

		/**
		 * Filters the language the readability checks read the text in.
		 *
		 * @param string $language Two-letter language code.
		 */
		$language = (string) apply_filters( 'seosonar_readability_language', strtolower( substr( $locale, 0, 2 ) ) );
		return 1 === preg_match( '/^[a-z]{2,3}$/', $language ) ? $language : 'en';
	}

	/**
	 * Words and phrases that link one idea to the next, ready to be looked
	 * for in a normalised sentence. Empty for a language without a list:
	 * the check is then left out, never guessed.
	 *
	 * @param string $language Two-letter language code.
	 * @return string[]
	 */
	public static function transition_words( string $language ): array {
		static $ready = array();
		if ( isset( $ready[ $language ] ) ) {
			return $ready[ $language ];
		}

		$lists = array(
			'en' => array( 'accordingly', 'additionally', 'afterwards', 'although', 'as a result', 'as soon as', 'as well as', 'because', 'besides', 'but', 'consequently', 'despite', 'earlier', 'especially', 'even if', 'even though', 'eventually', 'finally', 'first', 'firstly', 'for example', 'for instance', 'for this reason', 'furthermore', 'hence', 'however', 'in addition', 'in conclusion', 'in contrast', 'in fact', 'in order to', 'in other words', 'in short', 'in summary', 'in the same way', 'indeed', 'instead', 'lastly', 'later', 'likewise', 'meanwhile', 'moreover', 'namely', 'nevertheless', 'next', 'nonetheless', 'on the contrary', 'on the other hand', 'otherwise', 'overall', 'rather', 'second', 'secondly', 'similarly', 'since', 'so that', 'still', 'such as', 'that is', 'that is why', 'then', 'therefore', 'third', 'thirdly', 'though', 'thus', 'to sum up', 'unless', 'until', 'whereas', 'while', 'yet' ),
			'fr' => array( 'a cause de', 'afin de', 'afin que', 'ainsi', 'alors', 'alors que', 'apres', 'au contraire', 'aussi', 'autrement dit', 'avant', 'bien que', 'bref', 'c est a dire', 'c est pourquoi', 'car', 'cependant', 'comme', 'd abord', 'd ailleurs', 'd autre part', 'd une part', 'de meme', 'de plus', 'de sorte que', 'depuis', 'des que', 'donc', 'du coup', 'en bref', 'en conclusion', 'en consequence', 'en effet', 'en fait', 'en outre', 'en particulier', 'en premier lieu', 'en resume', 'en revanche', 'en somme', 'enfin', 'ensuite', 'et puis', 'grace a', 'malgre', 'mais', 'meme si', 'neanmoins', 'notamment', 'or', 'par ailleurs', 'par consequent', 'par contre', 'par exemple', 'parce que', 'pendant que', 'pour finir', 'pour que', 'pourtant', 'premierement', 'puis', 'puisque', 'quand', 'quoique', 'sinon', 'surtout', 'tandis que', 'tout d abord', 'toutefois' ),
		);

		/**
		 * Filters the transition words of a language. Return a list to add
		 * a language, or more words to one that has a list.
		 *
		 * @param string[] $words    Words and phrases, in lower case.
		 * @param string   $language Two-letter language code.
		 */
		$words = apply_filters( 'seosonar_transition_words', isset( $lists[ $language ] ) ? $lists[ $language ] : array(), $language );

		$out = array();
		foreach ( array_slice( is_array( $words ) ? $words : array(), 0, 500 ) as $word ) {
			if ( is_string( $word ) ) {
				$plain = Panel::normalize( $word );
				if ( '' !== trim( $plain ) ) {
					$out[ $plain ] = $plain;
				}
			}
		}
		$ready[ $language ] = array_values( $out );
		return $ready[ $language ];
	}
}
