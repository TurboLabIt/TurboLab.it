<?php
/**
*
* @package phpBB Extension - TurboLab.it Forum SEO
* @copyright (c) 2026 TurboLab.it
* @license http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
*
*/

namespace turbolabit\seo;

/**
* A post as phpBB has rendered it for whoever opened the page: what they may not see isn't here to be read either
*/
class post_reader
{
	/** not the author's words: the posts they quote, phpBB's and the spoiler's buttons, the spoiler's copy of its content */
	const string NOT_TEXT	= 'blockquote, .codebox > p, .spoiler_button, noscript, script, style, iframe';

	/** on lines of their own */
	const array BLOCKS		= ['div', 'p', 'ul', 'ol', 'li', 'pre', 'dl', 'dt', 'dd', 'hr'];

	protected \Dom\HTMLElement $body;

	public function __construct(string $html)
	{
		$this->body = \Dom\HTMLDocument::createFromString("<!DOCTYPE html><body>$html", LIBXML_NOERROR, 'UTF-8')->body;
	}

	/** what its author wrote, as plain text */
	public function get_text() : string
	{
		// one empty line in a row at most
		return trim( (string)preg_replace(['/ ?\n ?/', '/\n{3,}/'], ["\n", "\n\n"], $this->read($this->body)) );
	}

	/** the images its author posted, smilies aside, that a page on HTTPS can show */
	public function get_images() : array
	{
		$images = [];

		foreach($this->body->querySelectorAll('img.postimage[src^="https://"]') as $image)
		{
			if( $image->closest('blockquote') === null )
			{
				$images[] = $image->getAttribute('src');
			}
		}

		return array_values( array_unique($images) );
	}

	protected function read(\Dom\Element $element, bool $is_code = false) : string
	{
		$text = '';

		foreach($element->childNodes as $node)
		{
			$text .= match(true)
			{
				// outside code, a new line in the HTML is a space
				$node instanceof \Dom\Text					=> $is_code ? $node->data : preg_replace('/\s+/u', ' ', $node->data),
				!$node instanceof \Dom\Element				=> '',
				$node->matches(static::NOT_TEXT)			=> '',
				$node->localName === 'br'					=> "\n",
				// a smiley is its code or its emoji
				$node->localName === 'img'					=> $node->classList->contains('smilies') ? $node->getAttribute('alt') : '',
				in_array($node->localName, static::BLOCKS)	=> "\n" . $this->read($node, $is_code || $node->localName === 'pre') . "\n",
				default										=> $this->read($node, $is_code)
			};
		}

		return $text;
	}
}
