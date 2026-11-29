<?php
/**
*
* @package phpBB Extension - HTTPS on image hoster
* @copyright (c) 2015 TurboLab.it
* @license http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
*
*/

namespace turbolabit\httpsonimg\event;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class listener implements EventSubscriberInterface
{
	protected \phpbb\config\config $config;

	protected \phpbb\template\twig\twig $template;

	protected \phpbb\user $user;

	protected string $root_path;
	
	protected array $https_image_hoster	= array(
					'imgur.com',
					'imageshack.com',
					'imageshack.us',
					'tapatalk.imageshack.com'
	);

	public function __construct(\phpbb\config\config $config, \phpbb\template\twig\twig $template, \phpbb\user $user, string $root_path)
	{
		$this->config		= $config;
		$this->template		= $template;
		$this->user			= $user;
		$this->root_path	= $root_path;
	}
	
	static public function getSubscribedEvents() : array
	{
		return array('core.modify_text_for_display_after'	=> 'replace_img_with_https');
	}
	
	/**
	* Rewrites http:// to https:// in the src of the images hosted by the $https_image_hoster domains
	*/
	public function replace_img_with_https(\phpbb\event\data $event)
	{
		$text	= "<wrapper>" . $event["text"]  . "</wrapper>";				//prevent DOCTYPE, HEAD, BODY output
		$text	= mb_encode_numericentity($text, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');	//preserve UTF-8 char
		
		$dom 	= new \DOMDocument;
		libxml_use_internal_errors(true);									//prevents warning on partial html
		$dom->loadHTML($text);
		$elements = $dom->getElementsByTagName('img');
		
		foreach ($elements as $element)
		{
			$src	= $element->getAttribute('src');
			$src	= trim($src);
			
			if ( $src != '' && !str_contains($src, 'https://') )
			{
				$host		= parse_url($src, PHP_URL_HOST);
				
				if(is_string($host) && trim($host) != '')
				{
					$hostParts	= explode('.', $host);
					$hostParts	= array_reverse($hostParts);
					$host		= $hostParts[1] . '.' . $hostParts[0];
				
					//special case: something.co.uk
					if($hostParts[1]=='co' && $hostParts[2]=='uk')
					{
						$host	= $hostParts[2] . '.' . $host;
					}
					
					$host	= mb_strtolower($host);
					
					if(in_array($host, $this->https_image_hoster))
					{
						$src	= str_ireplace('http://', 'https://', $src);
						$element->setAttribute('src', $src);
					}
				}
			}
		}
		
		$event["text"] = $dom->saveHTML($dom->getElementsByTagName('wrapper')->item(0));
	}
}
