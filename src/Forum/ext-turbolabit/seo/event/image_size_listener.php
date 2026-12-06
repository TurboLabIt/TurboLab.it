<?php
/**
*
* @package phpBB Extension - TurboLab.it Forum SEO
* @copyright (c) 2026 TurboLab.it
* @license http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
*
*/

namespace turbolabit\seo\event;
use App\Enum\ImageSize;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
* The site's own images in a post, such as the one at the top of the comments to each article, come with their size, so
* the browser keeps their place while they arrive. Without it, the text under them jumped down as the page loaded: a CLS
* of 0.07 to 0.10 on a desktop, which Google's Core Web Vitals reported on the forum's topics (2026-12-06)
*/
class image_size_listener implements EventSubscriberInterface
{
	const string PROJECT_DIR	= __DIR__ . '/../../../../../';
	const string ORIGINALS_DIR	= self::PROJECT_DIR . 'var/uploaded-assets/images/originals/';
	const int FILES_PER_FOLDER	= 5000;									// App\Service\Cms\Image::HOW_MANY_FILES_PER_FOLDER
	const array FORMATS			= ['png', 'jpg', 'webp', 'avif', 'gif'];	// App\Enum\ImageFormat

	const string IMAGE_REGEX	= '#<img src="https?://(?:[a-z0-9-]+\.)?turbolab\.it/immagini/([^"]+)" class="postimage"#';

	#[\Override]
	public static function getSubscribedEvents() : array
	{
		return ['core.viewtopic_modify_post_row' => 'add_sizes'];
	}

	public function add_sizes(\phpbb\event\data $event) : void
	{
		$post_row = $event['post_row'];

		$post_row['MESSAGE'] = preg_replace_callback(static::IMAGE_REGEX, function(array $match)
		{
			$size = $this->get_size($match[1]);
			// narrower than that on a small screen, in proportion
			return $match[0] . ( empty($size) ? '' : " width=\"$size[0]\" height=\"$size[1]\" style=\"height:auto\"" );

		}, $post_row['MESSAGE']) ?? $post_row['MESSAGE'];

		$event['post_row'] = $post_row;
	}

	/** [width, height] of the image at /immagini/$path, or null: App\Service\Cms\Image::getBuildDimensions() */
	protected function get_size(string $path) : ?array
	{
		// reg/6/the-title-28333.avif, or 28333/reg
		if( !preg_match('#^(?:([a-z]+)/\d+/[^/]*-(\d+)\.|(\d+)/([a-z]+)$)#', $path, $match) )
		{
			return null;
		}

		require_once static::PROJECT_DIR . 'src/Enum/ImageSize.php';

		$id			= (int)($match[3] ?? $match[2]);
		$box		= ImageSize::tryFrom($match[4] ?? $match[1]);
		$file		= static::ORIGINALS_DIR . ceil($id / static::FILES_PER_FOLDER) . "/$id.";
		$format		= array_find(static::FORMATS, fn(string $format) => is_file($file . $format));
		$original	= $box === null || $format === null ? null : @getimagesize($file . $format);

		if( empty($original[0]) || empty($original[1]) )
		{
			return null;
		}

		// fitted into the box, never enlarged
		$scale = min(1, $box->getWidth() / $original[0], $box->getHeight() / $original[1]);

		return [ max(1, (int)round($original[0] * $scale)), max(1, (int)round($original[1] * $scale)) ];
	}
}
