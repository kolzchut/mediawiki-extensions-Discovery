<?php
/**
 * @license MIT
 * @file
 */

namespace MediaWiki\Extension\Discovery\Api;

use ApiBase;
use MediaWiki\Extension\Promoter\Ad;
use MediaWiki\Extension\Promoter\AdCampaign;
use MediaWiki\Extension\Promoter\AdDataException;
use MediaWiki\Extension\Promoter\AdExistenceException;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\MalformedTitleException;
use Skin;
use Title;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Timestamp\TimestampException;

class DiscoveryAPI extends ApiBase {

	/** @var array */
	protected $ads = [];

	/** @var array URLs to be excluded from further DB queries */
	protected $excludedUrls = [];

	/** @var array */
	protected $config = [];

	private const MAX_AD_ITEMS = 4;

	/**
	 * @inheritDoc
	 */
	protected function getAllowedParams() {
		return [
			'title' => [
				ParamValidator::PARAM_TYPE => 'string',
				// Kept for older clients, such as a browser still running the previous
				// version of the module; the widget itself queries by page ID.
				ParamValidator::PARAM_DEPRECATED => true,
			],
			'pageid' => [
				ParamValidator::PARAM_TYPE => 'integer',
			],
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function getExamplesMessages() {
		return [
			'action=discovery&pageid=123' => 'apihelp-discovery-example-pageid',
		];
	}

	/**
	 * @inheritDoc
	 */
	public function execute(): void {
		$fallbackCampaign = $this->getConfig()->get( 'PromoterFallbackCampaign' );
		$this->config = $this->getConfig()->get( 'DiscoveryConfig' );

		$queryResult = $this->getResult();
		$params = $this->extractRequestParams();
		// Requires exactly one of title/pageid, and dies with invalidtitle for an
		// unparseable title and nosuchpageid for an unknown page ID.
		$title = $this->getTitleFromTitleOrPageId( $params );

		// Only reachable by title: a title from a page ID always exists
		if ( !$title->exists() ) {
			$this->dieWithError(
				[ 'apierror-missingtitle-byname', wfEscapeWikiText( $title->getPrefixedText() ) ],
				'missingtitle'
			);
		}

		// Allow short caching. Set only once the request is known to be valid: the error
		// path keeps whatever max-age was set, and an error should not be cached at all.
		$this->getMain()->setCacheMaxAge( 300 );

		// Get page categories
		$categories = $this->getCategoriesByTitle( $title );
		$this->config['priorityCategories'] = str_replace( ' ', '_', $this->config['priorityCategories'] );
		$prioritizedCategories = array_intersect( (array)$this->config['priorityCategories'], $categories );

		$shouldPrioritizeCategories = count( $prioritizedCategories ) > 0;

		// Get campaigns based on page categories
		$campaigns = $this->getCampaignsByCategories(
			$shouldPrioritizeCategories ? $prioritizedCategories : $categories
		);

		// Do not load ads that link to this very page
		$this->excludedUrls[] = $title->getFullText();

		// Get a fixed number of random ads from current active campaigns
		$this->ads = $this->getCampaignAds( $campaigns, $this->excludedUrls );

		if ( !$shouldPrioritizeCategories && count( $this->ads ) < self::MAX_AD_ITEMS ) {
		// if $this->ads isn't full, fill it with ads from the General campaign
			$this->fillMissingAds( $this->ads, $fallbackCampaign, self::MAX_AD_ITEMS );
		}

		$result = [
			'ads' => $this->ads
		];

		$queryResult->addValue( null, 'discovery', $result );
	}

	/**
	 * Fill an array of ads to match its max value
	 *
	 * @param array &$adsArray The array to add ads to
	 * @param string $fallbackCampaign The name of the campaign to fetch ads from
	 * @param int $limit Ad limit
	 * @return void
	 */
	private function fillMissingAds( &$adsArray, $fallbackCampaign, $limit ): void {
		$generalCampaign = $this->getCampaignAds(
			[ $fallbackCampaign ], $this->excludedUrls, $limit - count( $adsArray )
		);
		// For potential future analytics
		foreach ( $generalCampaign as &$ad ) {
			$ad['type'] = 'fallback';
		}

		$adsArray = array_merge( $adsArray, $generalCampaign );
	}

	/**
	 * Get active ads from active campaigns, initialize them and return a normalized structure
	 *
	 * @param array $campaigns array of campaign names to include
	 * @param array $excludedUrls array of URLs to ignore (normally $this->urls)
	 * @param int $limit max number of ads to fetch
	 *
	 * @return array
	 * @throws \MWException
	 * @throws AdDataException
	 * @throws AdExistenceException
	 * @throws TimestampException
	 */
	public function getCampaignAds(
		array $campaigns = [],
		array $excludedUrls = [],
		$limit = self::MAX_AD_ITEMS
	) {
		$adsToMap = AdCampaign::getCampaignAds( $campaigns, $excludedUrls, $limit );
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$server = $config->get( 'Server' );

		$ads = array_map( function ( $adItem ) use ( $server ) {
			$ad = Ad::fromId( $adItem->ad_id );

			$url = $this->excludedUrls[] = $ad->getMainLink();
			$url = empty( $url ) ? null : Skin::makeInternalOrExternalUrl( $url );
			$url = MediaWikiServices::getInstance()->getUrlUtils()->expand( $url );

			// The default URL type, unless... ->
			$urlType = 'internal';
			$blogUrl = $this->config['blogUrl'];
			if ( str_contains( $url, $blogUrl ) ) {
				$urlType = 'blog';
			} elseif ( !str_contains( $url, $server ) ) {
				$urlType = 'external';
			}

			return [
				'name'       => $ad->getName(),
				'content'    => $ad->getBodyContent(),
				'url'        => $url,
				'urlType'    => $urlType,
				'indicators' => [
					'new' => (int)$ad->isNew()
				]
			];
		}, $adsToMap );

		return $ads;
	}

	/**
	 * getCampaignsByCategories
	 *
	 * @param array $categories
	 * @return array
	 */
	public function getCampaignsByCategories( $categories ): array {
		$campaigns = AdCampaign::getCampaignNames();

		// Make sure the names of categories and campaigns are formatted as db_keys
		$campaigns = str_replace( ' ', '_', $campaigns );
		$categories = str_replace( ' ', '_', $categories );
		$campaigns = array_intersect( $categories, $campaigns );
		$result    = array_values( $campaigns );

		return !empty( $result ) ? $result : [];
	}

	/**
	 * getCategoriesByTitle
	 *
	 * @param Title $title
	 * @return array
	 * @throws MalformedTitleException
	 */
	public function getCategoriesByTitle( Title $title ): array {
		$categories = $title->getParentCategories();
		$titleParser = MediaWikiServices::getInstance()->getTitleParser();

		$categories = array_keys( $categories );
		$categories = array_map( static function ( $item ) use ( $titleParser ) {
			return $titleParser->parseTitle( $item )->getDBkey();
		}, $categories );

		return empty( $categories ) ? [] : $categories;
	}

	/**
	 * Remove hashes from each element in an array of strings, return new array
	 *
	 * @param array $arr
	 * @return array
	 */
	public static function removeHashes( array $arr ): array {
		return array_map( static function ( $item ) {
			return preg_replace( '/#\d+#/', '', $item );
		}, $arr );
	}

	/**
	 * @param array $strings
	 * @return array
	 */
	public static function getTitlesFromTitleStrings( array $strings ) {
		$titlesArr = [];

		foreach ( $strings as $value ) {
			$titlesArr[] = Title::newFromDBkey( $value );
		}

		return $titlesArr;
	}

}
