<?php
/**
 * Schema: the types a page can carry, and their fields.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Every type is described here once, as data: its fields, where each goes
 * in the structured data, which ones Google needs for a rich result, and
 * which ones fill themselves from the page when left empty. The screen,
 * the saving and the output all read this one description.
 *
 * A field: key, label, kind (text, textarea, url, email, tel, date,
 * datetime, time, number, duration, clock, select, image, lines, check,
 * list), path (where it goes, dots for nested objects), and as needed:
 * auto (title, description, image, author, published, modified, url,
 * site, owner), options (select), item and key (lines made into objects),
 * value (what a ticked check writes), fields, item and nest (list),
 * help, max.
 */
final class Types {

	/**
	 * Most schemas one page may carry.
	 */
	const MAX_ITEMS = 5;

	/**
	 * Most rows in one list (questions, steps, opening hours…).
	 */
	const MAX_ROWS = 50;

	/**
	 * Every type, by its key.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		static $all = null;
		if ( null !== $all ) {
			return $all;
		}

		$address = static function ( string $base ): array {
			return array(
				array( 'key' => 'street', 'label' => __( 'Street address', 'seosonar' ), 'kind' => 'text', 'path' => $base . '.streetAddress' ),
				array( 'key' => 'city', 'label' => __( 'City', 'seosonar' ), 'kind' => 'text', 'path' => $base . '.addressLocality' ),
				array( 'key' => 'region', 'label' => __( 'Region', 'seosonar' ), 'kind' => 'text', 'path' => $base . '.addressRegion' ),
				array( 'key' => 'postal', 'label' => __( 'Postal code', 'seosonar' ), 'kind' => 'text', 'path' => $base . '.postalCode', 'max' => 20 ),
				array( 'key' => 'country', 'label' => __( 'Country', 'seosonar' ), 'kind' => 'text', 'path' => $base . '.addressCountry', 'max' => 60, 'help' => __( 'Its two-letter code is best, such as FR or US.', 'seosonar' ) ),
			);
		};
		$availability = array(
			'https://schema.org/InStock'             => __( 'In stock', 'seosonar' ),
			'https://schema.org/OutOfStock'          => __( 'Out of stock', 'seosonar' ),
			'https://schema.org/PreOrder'            => __( 'Pre-order', 'seosonar' ),
			'https://schema.org/BackOrder'           => __( 'Back order', 'seosonar' ),
			'https://schema.org/LimitedAvailability' => __( 'Limited availability', 'seosonar' ),
			'https://schema.org/SoldOut'             => __( 'Sold out', 'seosonar' ),
			'https://schema.org/Discontinued'        => __( 'Discontinued', 'seosonar' ),
		);
		$currency = array( 'key' => 'currency', 'label' => __( 'Currency', 'seosonar' ), 'kind' => 'text', 'path' => 'offers.priceCurrency', 'max' => 3, 'help' => __( 'Three letters, such as EUR or USD.', 'seosonar' ) );
		$days     = array(
			'Monday'    => __( 'Monday', 'seosonar' ),
			'Tuesday'   => __( 'Tuesday', 'seosonar' ),
			'Wednesday' => __( 'Wednesday', 'seosonar' ),
			'Thursday'  => __( 'Thursday', 'seosonar' ),
			'Friday'    => __( 'Friday', 'seosonar' ),
			'Saturday'  => __( 'Saturday', 'seosonar' ),
			'Sunday'    => __( 'Sunday', 'seosonar' ),
		);
		$business = array_merge(
			array(
				array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'owner' ),
				array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
				array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
				array( 'key' => 'phone', 'label' => __( 'Phone', 'seosonar' ), 'kind' => 'tel', 'path' => 'telephone' ),
				array( 'key' => 'email', 'label' => __( 'E-mail', 'seosonar' ), 'kind' => 'email', 'path' => 'email' ),
				array( 'key' => 'price_range', 'label' => __( 'Price range', 'seosonar' ), 'kind' => 'text', 'path' => 'priceRange', 'max' => 20, 'help' => __( 'Such as €€ or 10–50 €.', 'seosonar' ) ),
			),
			$address( 'address' ),
			array(
				array( 'key' => 'latitude', 'label' => __( 'Latitude', 'seosonar' ), 'kind' => 'number', 'path' => 'geo.latitude' ),
				array( 'key' => 'longitude', 'label' => __( 'Longitude', 'seosonar' ), 'kind' => 'number', 'path' => 'geo.longitude' ),
				array(
					'key'    => 'hours',
					'label'  => __( 'Opening hours', 'seosonar' ),
					'kind'   => 'list',
					'path'   => 'openingHoursSpecification',
					'item'   => 'OpeningHoursSpecification',
					'add'    => __( '+ Add opening hours', 'seosonar' ),
					'fields' => array(
						array( 'key' => 'day', 'label' => __( 'Day', 'seosonar' ), 'kind' => 'select', 'path' => 'dayOfWeek', 'options' => $days ),
						array( 'key' => 'opens', 'label' => __( 'Opens', 'seosonar' ), 'kind' => 'time', 'path' => 'opens' ),
						array( 'key' => 'closes', 'label' => __( 'Closes', 'seosonar' ), 'kind' => 'time', 'path' => 'closes' ),
					),
				),
			)
		);
		$business_nest = array(
			'address' => 'PostalAddress',
			'geo'     => 'GeoCoordinates',
		);

		$all = array(
			'Article'             => array(
				'label'    => __( 'Article', 'seosonar' ),
				'help'     => __( 'A blog post, a news story, a guide.', 'seosonar' ),
				'subtypes' => array(
					'Article'     => __( 'Article', 'seosonar' ),
					'BlogPosting' => __( 'Blog post', 'seosonar' ),
					'NewsArticle' => __( 'News article', 'seosonar' ),
				),
				'fields'   => array(
					array( 'key' => 'headline', 'label' => __( 'Headline', 'seosonar' ), 'kind' => 'text', 'path' => 'headline', 'auto' => 'title', 'max' => 110 ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'author', 'label' => __( 'Author', 'seosonar' ), 'kind' => 'text', 'path' => 'author.name', 'auto' => 'author' ),
					array( 'key' => 'author_url', 'label' => __( 'Author page', 'seosonar' ), 'kind' => 'url', 'path' => 'author.url' ),
					array( 'key' => 'published', 'label' => __( 'Published on', 'seosonar' ), 'kind' => 'datetime', 'path' => 'datePublished', 'auto' => 'published' ),
					array( 'key' => 'modified', 'label' => __( 'Updated on', 'seosonar' ), 'kind' => 'datetime', 'path' => 'dateModified', 'auto' => 'modified' ),
				),
				'nest'     => array( 'author' => 'Person' ),
				'required' => array( 'headline' ),
			),
			'Book'                => array(
				'label'    => __( 'Book', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Title of the book', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'author', 'label' => __( 'Author', 'seosonar' ), 'kind' => 'text', 'path' => 'author.name' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Cover', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'isbn', 'label' => 'ISBN', 'kind' => 'text', 'path' => 'isbn', 'max' => 20 ),
					array(
						'key'     => 'format',
						'label'   => __( 'Format', 'seosonar' ),
						'kind'    => 'select',
						'path'    => 'bookFormat',
						'options' => array(
							'https://schema.org/Hardcover'       => __( 'Hardcover', 'seosonar' ),
							'https://schema.org/Paperback'       => __( 'Paperback', 'seosonar' ),
							'https://schema.org/EBook'           => __( 'E-book', 'seosonar' ),
							'https://schema.org/AudiobookFormat' => __( 'Audiobook', 'seosonar' ),
						),
					),
					array( 'key' => 'pages', 'label' => __( 'Number of pages', 'seosonar' ), 'kind' => 'number', 'path' => 'numberOfPages' ),
					array( 'key' => 'published', 'label' => __( 'Published on', 'seosonar' ), 'kind' => 'date', 'path' => 'datePublished' ),
					array( 'key' => 'publisher', 'label' => __( 'Publisher', 'seosonar' ), 'kind' => 'text', 'path' => 'publisher.name' ),
				),
				'nest'     => array(
					'author'    => 'Person',
					'publisher' => 'Organization',
				),
				'required' => array( 'name', 'author' ),
			),
			'Course'              => array(
				'label'    => __( 'Course', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'provider', 'label' => __( 'Given by', 'seosonar' ), 'kind' => 'text', 'path' => 'provider.name', 'auto' => 'owner' ),
					array( 'key' => 'provider_url', 'label' => __( 'Website of the school or teacher', 'seosonar' ), 'kind' => 'url', 'path' => 'provider.sameAs' ),
					array( 'key' => 'code', 'label' => __( 'Course code', 'seosonar' ), 'kind' => 'text', 'path' => 'courseCode', 'max' => 40 ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
				),
				'nest'     => array( 'provider' => 'Organization' ),
				'required' => array( 'name', 'description', 'provider' ),
			),
			'Event'               => array(
				'label'    => __( 'Event', 'seosonar' ),
				'help'     => __( 'A concert, a show, a fair, a class on a given day.', 'seosonar' ),
				'subtypes' => array(
					'Event'          => __( 'Event', 'seosonar' ),
					'BusinessEvent'  => __( 'Business event', 'seosonar' ),
					'EducationEvent' => __( 'Education event', 'seosonar' ),
					'MusicEvent'     => __( 'Concert', 'seosonar' ),
					'SportsEvent'    => __( 'Sports event', 'seosonar' ),
					'TheaterEvent'   => __( 'Theatre', 'seosonar' ),
					'Festival'       => __( 'Festival', 'seosonar' ),
					'ExhibitionEvent' => __( 'Exhibition', 'seosonar' ),
					'SaleEvent'      => __( 'Sale', 'seosonar' ),
				),
				'fields'   => array_merge(
					array(
						array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
						array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
						array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
						array( 'key' => 'start', 'label' => __( 'Starts', 'seosonar' ), 'kind' => 'datetime', 'path' => 'startDate' ),
						array( 'key' => 'end', 'label' => __( 'Ends', 'seosonar' ), 'kind' => 'datetime', 'path' => 'endDate' ),
						array(
							'key'     => 'status',
							'label'   => __( 'Status', 'seosonar' ),
							'kind'    => 'select',
							'path'    => 'eventStatus',
							'options' => array(
								'https://schema.org/EventScheduled'   => __( 'Scheduled', 'seosonar' ),
								'https://schema.org/EventRescheduled' => __( 'Moved to another date', 'seosonar' ),
								'https://schema.org/EventPostponed'   => __( 'Postponed, new date not known', 'seosonar' ),
								'https://schema.org/EventMovedOnline' => __( 'Moved online', 'seosonar' ),
								'https://schema.org/EventCancelled'   => __( 'Cancelled', 'seosonar' ),
							),
						),
						array(
							'key'     => 'mode',
							'label'   => __( 'Where it takes place', 'seosonar' ),
							'kind'    => 'select',
							'path'    => 'eventAttendanceMode',
							'options' => array(
								'https://schema.org/OfflineEventAttendanceMode' => __( 'At a place', 'seosonar' ),
								'https://schema.org/OnlineEventAttendanceMode'  => __( 'Online', 'seosonar' ),
								'https://schema.org/MixedEventAttendanceMode'   => __( 'Both', 'seosonar' ),
							),
						),
						array( 'key' => 'place', 'label' => __( 'Name of the place', 'seosonar' ), 'kind' => 'text', 'path' => 'location.name' ),
					),
					$address( 'location.address' ),
					array(
						array( 'key' => 'online', 'label' => __( 'Address to follow it online', 'seosonar' ), 'kind' => 'url', 'path' => '' ),
						array( 'key' => 'organizer', 'label' => __( 'Organizer', 'seosonar' ), 'kind' => 'text', 'path' => 'organizer.name', 'auto' => 'owner' ),
						array( 'key' => 'organizer_url', 'label' => __( 'Website of the organizer', 'seosonar' ), 'kind' => 'url', 'path' => 'organizer.url' ),
						array( 'key' => 'performer', 'label' => __( 'Performer', 'seosonar' ), 'kind' => 'text', 'path' => 'performer.name' ),
						array( 'key' => 'price', 'label' => __( 'Ticket price', 'seosonar' ), 'kind' => 'number', 'path' => 'offers.price' ),
						$currency,
						array( 'key' => 'availability', 'label' => __( 'Tickets', 'seosonar' ), 'kind' => 'select', 'path' => 'offers.availability', 'options' => $availability ),
						array( 'key' => 'ticket_url', 'label' => __( 'Where to buy tickets', 'seosonar' ), 'kind' => 'url', 'path' => 'offers.url', 'auto' => 'url' ),
						array( 'key' => 'on_sale', 'label' => __( 'Tickets on sale from', 'seosonar' ), 'kind' => 'datetime', 'path' => 'offers.validFrom' ),
					)
				),
				'nest'     => array(
					'location'         => 'Place',
					'location.address' => 'PostalAddress',
					'organizer'        => 'Organization',
					'performer'        => 'PerformingGroup',
					'offers'           => 'Offer',
				),
				'required' => array( 'name', 'start' ),
			),
			'FAQPage'             => array(
				'label'    => __( 'FAQ', 'seosonar' ),
				'help'     => __( 'Questions and their answers, as written on the page.', 'seosonar' ),
				'fields'   => array(
					array(
						'key'    => 'questions',
						'label'  => __( 'Questions', 'seosonar' ),
						'kind'   => 'list',
						'path'   => 'mainEntity',
						'item'   => 'Question',
						'nest'   => array( 'acceptedAnswer' => 'Answer' ),
						'add'    => __( '+ Add a question', 'seosonar' ),
						'fields' => array(
							array( 'key' => 'question', 'label' => __( 'Question', 'seosonar' ), 'kind' => 'text', 'path' => 'name' ),
							array( 'key' => 'answer', 'label' => __( 'Answer', 'seosonar' ), 'kind' => 'textarea', 'path' => 'acceptedAnswer.text', 'max' => 2000 ),
						),
						'needs'  => array( 'question', 'answer' ),
					),
				),
				'required' => array( 'questions' ),
			),
			'HowTo'               => array(
				'label'    => __( 'How-to', 'seosonar' ),
				'help'     => __( 'Steps to do something.', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'time', 'label' => __( 'Time it takes, in minutes', 'seosonar' ), 'kind' => 'duration', 'path' => 'totalTime' ),
					array( 'key' => 'cost', 'label' => __( 'Cost', 'seosonar' ), 'kind' => 'number', 'path' => 'estimatedCost.value' ),
					array( 'key' => 'currency', 'label' => __( 'Currency', 'seosonar' ), 'kind' => 'text', 'path' => 'estimatedCost.currency', 'max' => 3 ),
					array( 'key' => 'supplies', 'label' => __( 'What you need', 'seosonar' ), 'kind' => 'lines', 'path' => 'supply', 'item' => 'HowToSupply', 'help' => __( 'One per line.', 'seosonar' ) ),
					array( 'key' => 'tools', 'label' => __( 'Tools', 'seosonar' ), 'kind' => 'lines', 'path' => 'tool', 'item' => 'HowToTool', 'help' => __( 'One per line.', 'seosonar' ) ),
					array(
						'key'    => 'steps',
						'label'  => __( 'Steps', 'seosonar' ),
						'kind'   => 'list',
						'path'   => 'step',
						'item'   => 'HowToStep',
						'add'    => __( '+ Add a step', 'seosonar' ),
						'fields' => array(
							array( 'key' => 'name', 'label' => __( 'Step', 'seosonar' ), 'kind' => 'text', 'path' => 'name' ),
							array( 'key' => 'text', 'label' => __( 'What to do', 'seosonar' ), 'kind' => 'textarea', 'path' => 'text', 'max' => 2000 ),
						),
						'needs'  => array( 'text' ),
					),
				),
				'nest'     => array( 'estimatedCost' => 'MonetaryAmount' ),
				'required' => array( 'name', 'steps' ),
			),
			'JobPosting'          => array(
				'label'    => __( 'Job offer', 'seosonar' ),
				'fields'   => array_merge(
					array(
						array( 'key' => 'title', 'label' => __( 'Job title', 'seosonar' ), 'kind' => 'text', 'path' => 'title', 'auto' => 'title' ),
						array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description', 'max' => 5000 ),
						array( 'key' => 'posted', 'label' => __( 'Posted on', 'seosonar' ), 'kind' => 'date', 'path' => 'datePosted', 'auto' => 'published' ),
						array( 'key' => 'until', 'label' => __( 'Open until', 'seosonar' ), 'kind' => 'date', 'path' => 'validThrough' ),
						array(
							'key'     => 'type',
							'label'   => __( 'Contract', 'seosonar' ),
							'kind'    => 'select',
							'path'    => 'employmentType',
							'options' => array(
								'FULL_TIME'  => __( 'Full time', 'seosonar' ),
								'PART_TIME'  => __( 'Part time', 'seosonar' ),
								'CONTRACTOR' => __( 'Contractor', 'seosonar' ),
								'TEMPORARY'  => __( 'Temporary', 'seosonar' ),
								'INTERN'     => __( 'Internship', 'seosonar' ),
								'VOLUNTEER'  => __( 'Volunteer', 'seosonar' ),
								'PER_DIEM'   => __( 'By the day', 'seosonar' ),
								'OTHER'      => __( 'Other', 'seosonar' ),
							),
						),
						array( 'key' => 'employer', 'label' => __( 'Employer', 'seosonar' ), 'kind' => 'text', 'path' => 'hiringOrganization.name', 'auto' => 'owner' ),
						array( 'key' => 'employer_url', 'label' => __( 'Website of the employer', 'seosonar' ), 'kind' => 'url', 'path' => 'hiringOrganization.sameAs', 'auto' => 'home' ),
					),
					$address( 'jobLocation.address' ),
					array(
						array( 'key' => 'remote', 'label' => __( 'Remote work', 'seosonar' ), 'kind' => 'check', 'path' => 'jobLocationType', 'value' => 'TELECOMMUTE' ),
						array( 'key' => 'remote_country', 'label' => __( 'Remote: country of the applicants', 'seosonar' ), 'kind' => 'text', 'path' => 'applicantLocationRequirements.name', 'max' => 60 ),
						array( 'key' => 'salary_min', 'label' => __( 'Salary from', 'seosonar' ), 'kind' => 'number', 'path' => 'baseSalary.value.minValue' ),
						array( 'key' => 'salary_max', 'label' => __( 'Salary up to', 'seosonar' ), 'kind' => 'number', 'path' => 'baseSalary.value.maxValue' ),
						array( 'key' => 'salary_currency', 'label' => __( 'Currency', 'seosonar' ), 'kind' => 'text', 'path' => 'baseSalary.currency', 'max' => 3 ),
						array(
							'key'     => 'salary_unit',
							'label'   => __( 'Salary per', 'seosonar' ),
							'kind'    => 'select',
							'path'    => 'baseSalary.value.unitText',
							'options' => array(
								'HOUR'  => __( 'Hour', 'seosonar' ),
								'DAY'   => __( 'Day', 'seosonar' ),
								'WEEK'  => __( 'Week', 'seosonar' ),
								'MONTH' => __( 'Month', 'seosonar' ),
								'YEAR'  => __( 'Year', 'seosonar' ),
							),
						),
					)
				),
				'nest'     => array(
					'hiringOrganization'            => 'Organization',
					'jobLocation'                   => 'Place',
					'jobLocation.address'           => 'PostalAddress',
					'applicantLocationRequirements' => 'Country',
					'baseSalary'                    => 'MonetaryAmount',
					'baseSalary.value'              => 'QuantitativeValue',
				),
				'required' => array( 'title', 'description', 'posted', 'employer' ),
			),
			'LocalBusiness'       => array(
				'label'    => __( 'Local business', 'seosonar' ),
				'help'     => __( 'A shop, an office, a workshop people can visit.', 'seosonar' ),
				'subtypes' => array(
					'LocalBusiness'        => __( 'Local business', 'seosonar' ),
					'Store'                => __( 'Shop', 'seosonar' ),
					'HardwareStore'        => __( 'Hardware shop', 'seosonar' ),
					'ElectronicsStore'     => __( 'Electronics shop', 'seosonar' ),
					'HomeAndConstructionBusiness' => __( 'Building trade', 'seosonar' ),
					'Electrician'          => __( 'Electrician', 'seosonar' ),
					'Plumber'              => __( 'Plumber', 'seosonar' ),
					'AutoRepair'           => __( 'Garage', 'seosonar' ),
					'BeautySalon'          => __( 'Beauty salon', 'seosonar' ),
					'HairSalon'            => __( 'Hairdresser', 'seosonar' ),
					'Dentist'              => __( 'Dentist', 'seosonar' ),
					'MedicalClinic'        => __( 'Clinic', 'seosonar' ),
					'LegalService'         => __( 'Legal office', 'seosonar' ),
					'AccountingService'    => __( 'Accountant', 'seosonar' ),
					'RealEstateAgent'      => __( 'Estate agent', 'seosonar' ),
					'LodgingBusiness'      => __( 'Hotel or lodging', 'seosonar' ),
					'SportsActivityLocation' => __( 'Sports hall', 'seosonar' ),
				),
				'fields'   => $business,
				'nest'     => $business_nest,
				'required' => array( 'name', 'street' ),
			),
			'MusicGroup'          => array(
				'label'    => __( 'Music', 'seosonar' ),
				'subtypes' => array(
					'MusicGroup'     => __( 'Band or artist', 'seosonar' ),
					'MusicAlbum'     => __( 'Album', 'seosonar' ),
					'MusicRecording' => __( 'Song', 'seosonar' ),
				),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'artist', 'label' => __( 'Artist, for an album or a song', 'seosonar' ), 'kind' => 'text', 'path' => 'byArtist.name' ),
					array( 'key' => 'genre', 'label' => __( 'Genre', 'seosonar' ), 'kind' => 'text', 'path' => 'genre', 'max' => 60 ),
					array( 'key' => 'url', 'label' => __( 'Where to listen', 'seosonar' ), 'kind' => 'url', 'path' => 'sameAs' ),
				),
				'nest'     => array( 'byArtist' => 'MusicGroup' ),
				'required' => array( 'name' ),
			),
			'Person'              => array(
				'label'    => __( 'Person', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'job', 'label' => __( 'Job title', 'seosonar' ), 'kind' => 'text', 'path' => 'jobTitle' ),
					array( 'key' => 'works_for', 'label' => __( 'Works for', 'seosonar' ), 'kind' => 'text', 'path' => 'worksFor.name' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Photo', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'email', 'label' => __( 'E-mail', 'seosonar' ), 'kind' => 'email', 'path' => 'email' ),
					array( 'key' => 'profiles', 'label' => __( 'Profiles elsewhere', 'seosonar' ), 'kind' => 'lines', 'path' => 'sameAs', 'url' => true, 'help' => __( 'One address per line: LinkedIn, a website…', 'seosonar' ) ),
				),
				'nest'     => array( 'worksFor' => 'Organization' ),
				'required' => array( 'name' ),
			),
			'Product'             => array(
				'label'    => __( 'Product', 'seosonar' ),
				'help'     => __( 'A product sold on a page that is not a WooCommerce product: those get theirs by themselves.', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'brand', 'label' => __( 'Brand', 'seosonar' ), 'kind' => 'text', 'path' => 'brand.name' ),
					array( 'key' => 'sku', 'label' => __( 'SKU', 'seosonar' ), 'kind' => 'text', 'path' => 'sku', 'max' => 70 ),
					array( 'key' => 'gtin', 'label' => __( 'GTIN, EAN or UPC', 'seosonar' ), 'kind' => 'text', 'path' => 'gtin', 'max' => 14 ),
					array( 'key' => 'mpn', 'label' => __( 'Manufacturer code (MPN)', 'seosonar' ), 'kind' => 'text', 'path' => 'mpn', 'max' => 70 ),
					array( 'key' => 'price', 'label' => __( 'Price', 'seosonar' ), 'kind' => 'number', 'path' => 'offers.price' ),
					$currency,
					array( 'key' => 'availability', 'label' => __( 'Availability', 'seosonar' ), 'kind' => 'select', 'path' => 'offers.availability', 'options' => $availability ),
					array(
						'key'     => 'condition',
						'label'   => __( 'Condition', 'seosonar' ),
						'kind'    => 'select',
						'path'    => 'offers.itemCondition',
						'options' => array(
							'https://schema.org/NewCondition'         => __( 'New', 'seosonar' ),
							'https://schema.org/RefurbishedCondition' => __( 'Refurbished', 'seosonar' ),
							'https://schema.org/UsedCondition'        => __( 'Used', 'seosonar' ),
						),
					),
					array( 'key' => 'until', 'label' => __( 'Price valid until', 'seosonar' ), 'kind' => 'date', 'path' => 'offers.priceValidUntil' ),
					array( 'key' => 'buy_url', 'label' => __( 'Where to buy', 'seosonar' ), 'kind' => 'url', 'path' => 'offers.url', 'auto' => 'url' ),
				),
				'nest'     => array(
					'brand'  => 'Brand',
					'offers' => 'Offer',
				),
				'required' => array( 'name', 'price', 'currency' ),
				'no_woo'   => true,
			),
			'ProfilePage'         => array(
				'label'    => __( 'Profile page', 'seosonar' ),
				'help'     => __( 'A page about one person: an author page, a team member.', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name of the person', 'seosonar' ), 'kind' => 'text', 'path' => 'mainEntity.name', 'auto' => 'title' ),
					array( 'key' => 'alternate', 'label' => __( 'Also known as', 'seosonar' ), 'kind' => 'text', 'path' => 'mainEntity.alternateName' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'mainEntity.description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Photo', 'seosonar' ), 'kind' => 'image', 'path' => 'mainEntity.image', 'auto' => 'image' ),
					array( 'key' => 'profiles', 'label' => __( 'Profiles elsewhere', 'seosonar' ), 'kind' => 'lines', 'path' => 'mainEntity.sameAs', 'url' => true, 'help' => __( 'One address per line.', 'seosonar' ) ),
					array( 'key' => 'created', 'label' => __( 'Page created on', 'seosonar' ), 'kind' => 'datetime', 'path' => 'dateCreated', 'auto' => 'published' ),
					array( 'key' => 'modified', 'label' => __( 'Page updated on', 'seosonar' ), 'kind' => 'datetime', 'path' => 'dateModified', 'auto' => 'modified' ),
				),
				'nest'     => array( 'mainEntity' => 'Person' ),
				'required' => array( 'name' ),
			),
			'Recipe'              => array(
				'label'    => __( 'Recipe', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Photo', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'author', 'label' => __( 'Author', 'seosonar' ), 'kind' => 'text', 'path' => 'author.name', 'auto' => 'author' ),
					array( 'key' => 'prep', 'label' => __( 'Preparation, in minutes', 'seosonar' ), 'kind' => 'duration', 'path' => 'prepTime' ),
					array( 'key' => 'cook', 'label' => __( 'Cooking, in minutes', 'seosonar' ), 'kind' => 'duration', 'path' => 'cookTime' ),
					array( 'key' => 'total', 'label' => __( 'In all, in minutes', 'seosonar' ), 'kind' => 'duration', 'path' => 'totalTime' ),
					array( 'key' => 'yield', 'label' => __( 'Serves', 'seosonar' ), 'kind' => 'text', 'path' => 'recipeYield', 'max' => 40 ),
					array( 'key' => 'category', 'label' => __( 'Course', 'seosonar' ), 'kind' => 'text', 'path' => 'recipeCategory', 'max' => 60, 'help' => __( 'Such as starter, dessert.', 'seosonar' ) ),
					array( 'key' => 'cuisine', 'label' => __( 'Cuisine', 'seosonar' ), 'kind' => 'text', 'path' => 'recipeCuisine', 'max' => 60 ),
					array( 'key' => 'calories', 'label' => __( 'Calories per serving', 'seosonar' ), 'kind' => 'text', 'path' => 'nutrition.calories', 'max' => 30 ),
					array( 'key' => 'keywords', 'label' => __( 'Keywords', 'seosonar' ), 'kind' => 'text', 'path' => 'keywords', 'max' => 200 ),
					array( 'key' => 'ingredients', 'label' => __( 'Ingredients', 'seosonar' ), 'kind' => 'lines', 'path' => 'recipeIngredient', 'help' => __( 'One per line.', 'seosonar' ) ),
					array( 'key' => 'instructions', 'label' => __( 'Instructions', 'seosonar' ), 'kind' => 'lines', 'path' => 'recipeInstructions', 'item' => 'HowToStep', 'item_key' => 'text', 'help' => __( 'One step per line.', 'seosonar' ) ),
				),
				'nest'     => array(
					'author'    => 'Person',
					'nutrition' => 'NutritionInformation',
				),
				'required' => array( 'name', 'image' ),
			),
			'Restaurant'          => array(
				'label'    => __( 'Restaurant', 'seosonar' ),
				'fields'   => array_merge(
					$business,
					array(
						array( 'key' => 'cuisine', 'label' => __( 'Cuisine', 'seosonar' ), 'kind' => 'text', 'path' => 'servesCuisine', 'max' => 60 ),
						array( 'key' => 'menu', 'label' => __( 'Menu', 'seosonar' ), 'kind' => 'url', 'path' => 'hasMenu' ),
						array(
							'key'     => 'reservations',
							'label'   => __( 'Reservations', 'seosonar' ),
							'kind'    => 'select',
							'path'    => 'acceptsReservations',
							'options' => array(
								'True'  => __( 'Accepted', 'seosonar' ),
								'False' => __( 'Not taken', 'seosonar' ),
							),
						),
					)
				),
				'nest'     => $business_nest,
				'required' => array( 'name', 'street' ),
			),
			'Service'             => array(
				'label'    => __( 'Service', 'seosonar' ),
				'help'     => __( 'Work you do for your customers: an installation, a repair, advice.', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'type', 'label' => __( 'Kind of service', 'seosonar' ), 'kind' => 'text', 'path' => 'serviceType', 'max' => 100 ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'provider', 'label' => __( 'Provided by', 'seosonar' ), 'kind' => 'text', 'path' => 'provider.name', 'auto' => 'owner' ),
					array( 'key' => 'area', 'label' => __( 'Area served', 'seosonar' ), 'kind' => 'text', 'path' => 'areaServed', 'max' => 120 ),
					array( 'key' => 'price', 'label' => __( 'Price', 'seosonar' ), 'kind' => 'number', 'path' => 'offers.price' ),
					$currency,
				),
				'nest'     => array(
					'provider' => 'Organization',
					'offers'   => 'Offer',
				),
				'required' => array( 'name' ),
			),
			'SoftwareApplication' => array(
				'label'    => __( 'Software or app', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Name', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'image', 'label' => __( 'Image', 'seosonar' ), 'kind' => 'image', 'path' => 'image', 'auto' => 'image' ),
					array( 'key' => 'system', 'label' => __( 'Runs on', 'seosonar' ), 'kind' => 'text', 'path' => 'operatingSystem', 'max' => 100, 'help' => __( 'Such as Windows, Android, WordPress.', 'seosonar' ) ),
					array(
						'key'     => 'category',
						'label'   => __( 'Category', 'seosonar' ),
						'kind'    => 'select',
						'path'    => 'applicationCategory',
						'options' => array(
							'BusinessApplication'      => __( 'Business', 'seosonar' ),
							'DeveloperApplication'     => __( 'Developer tools', 'seosonar' ),
							'DesignApplication'        => __( 'Design', 'seosonar' ),
							'EducationalApplication'   => __( 'Education', 'seosonar' ),
							'FinanceApplication'       => __( 'Finance', 'seosonar' ),
							'GameApplication'          => __( 'Game', 'seosonar' ),
							'HealthApplication'        => __( 'Health', 'seosonar' ),
							'MultimediaApplication'    => __( 'Multimedia', 'seosonar' ),
							'ShoppingApplication'      => __( 'Shopping', 'seosonar' ),
							'TravelApplication'        => __( 'Travel', 'seosonar' ),
							'UtilitiesApplication'     => __( 'Utilities', 'seosonar' ),
						),
					),
					array( 'key' => 'version', 'label' => __( 'Version', 'seosonar' ), 'kind' => 'text', 'path' => 'softwareVersion', 'max' => 30 ),
					array( 'key' => 'price', 'label' => __( 'Price', 'seosonar' ), 'kind' => 'number', 'path' => 'offers.price', 'help' => __( '0 for a free one.', 'seosonar' ) ),
					$currency,
				),
				'nest'     => array( 'offers' => 'Offer' ),
				'required' => array( 'name' ),
			),
			'VideoObject'         => array(
				'label'    => __( 'Video', 'seosonar' ),
				'fields'   => array(
					array( 'key' => 'name', 'label' => __( 'Title of the video', 'seosonar' ), 'kind' => 'text', 'path' => 'name', 'auto' => 'title' ),
					array( 'key' => 'description', 'label' => __( 'Description', 'seosonar' ), 'kind' => 'textarea', 'path' => 'description', 'auto' => 'description' ),
					array( 'key' => 'thumbnail', 'label' => __( 'Thumbnail', 'seosonar' ), 'kind' => 'image', 'path' => 'thumbnailUrl', 'auto' => 'image' ),
					array( 'key' => 'uploaded', 'label' => __( 'Published on', 'seosonar' ), 'kind' => 'datetime', 'path' => 'uploadDate', 'auto' => 'published' ),
					array( 'key' => 'duration', 'label' => __( 'Length', 'seosonar' ), 'kind' => 'clock', 'path' => 'duration', 'help' => __( 'Such as 3:25 or 1:02:40.', 'seosonar' ) ),
					array( 'key' => 'content', 'label' => __( 'Address of the video file', 'seosonar' ), 'kind' => 'url', 'path' => 'contentUrl' ),
					array( 'key' => 'embed', 'label' => __( 'Address of the player', 'seosonar' ), 'kind' => 'url', 'path' => 'embedUrl', 'help' => __( 'For YouTube: https://www.youtube.com/embed/ followed by the code of the video.', 'seosonar' ) ),
				),
				'required' => array( 'name', 'thumbnail', 'uploaded' ),
			),
		);

		/**
		 * Filters the schema types offered on edit screens. Each type is
		 * described as in this class.
		 *
		 * @param array<string,array> $all Type key => description.
		 */
		$filtered = apply_filters( 'seosonar_schema_types', $all );
		$all      = is_array( $filtered ) ? array_filter( $filtered, 'is_array' ) : $all;
		return $all;
	}

	/**
	 * One type, or null.
	 *
	 * @param mixed $key Type key.
	 */
	public static function get( $key ): ?array {
		$all = self::all();
		return is_string( $key ) && isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * The types offered for a content type: a WooCommerce product gets
	 * its Product data by itself, so it is not offered there.
	 *
	 * @param string $post_type Content type.
	 * @return array<string,string> Key => label.
	 */
	public static function offered( string $post_type ): array {
		$out = array();
		foreach ( self::all() as $key => $type ) {
			if ( 'product' === $post_type && ! empty( $type['no_woo'] ) && class_exists( 'WooCommerce' ) ) {
				continue;
			}
			$out[ $key ] = isset( $type['label'] ) ? (string) $type['label'] : $key;
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	/**
	 * A field of a type by its key.
	 *
	 * @param array  $type Type.
	 * @param string $key  Field key.
	 */
	public static function field( array $type, string $key ): ?array {
		foreach ( isset( $type['fields'] ) && is_array( $type['fields'] ) ? $type['fields'] : array() as $field ) {
			if ( isset( $field['key'] ) && $field['key'] === $key ) {
				return $field;
			}
		}
		return null;
	}
}
