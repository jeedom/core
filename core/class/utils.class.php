<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__ . '/../php/core.inc.php';

/**
 * Utility functions for Jeedom core system
 *
 * Provides helper methods for object conversion, JSON manipulation,
 * encryption/decryption and asynchronous execution
 *
 * @see config For system configuration
 * @see cron For async execution
 */
class utils {
	/*     * *************************Constantes****************************** */

	/** Extensions acceptées pour l'image d'un objet ou d'un équipement (saveImage). */
	const IMAGE_EXTENSIONS = array('.jpg', '.jpeg', '.png', '.gif', '.svg', '.webp');
	/** Taille maximale de ces images, en octets. */
	const IMAGE_MAX_SIZE = 5000000;

	/*     * *************************Attributs****************************** */

    /** @var array<string, ReflectionProperty[]> Cached reflection properties by class */
	private static $properties = array();

    /** @var string|null|false Encryption key */
	private static $jeedom_encryption = null;

	/*     * ***********************Methode static*************************** */

	/** Publie le fichier d'un seul renommage. Un script root peut le remettre à l'utilisateur du service. */
	public static function writeFileAtomic(string $path, string $contents, int $mode = 0600, ?int $uid = null, ?int $gid = null): void {
		$directory = realpath(dirname($path));
		$tmp = $directory === false ? false : tempnam($directory, '.jeedom-');
		if ($tmp === false) {
			throw new RuntimeException(__('Impossible de préparer le fichier', __FILE__) . ' ' . basename($path));
		}
		try {
			$root = ($uid !== null || $gid !== null) && posix_geteuid() === 0;
			if (dirname($tmp) !== $directory || file_put_contents($tmp, $contents) !== strlen($contents)
				|| !chmod($tmp, $mode) || ($root && $uid !== null && !chown($tmp, $uid))
				|| ($root && $gid !== null && !chgrp($tmp, $gid)) || !rename($tmp, $path)) {
				throw new RuntimeException(__('Impossible de publier le fichier', __FILE__) . ' ' . basename($path));
			}
		} finally {
			if (is_file($tmp)) {
				unlink($tmp);
			}
		}
	}

	/**
	 * Vérifie une image envoyée avant jeeObject::saveImage ou eqLogic::saveImage.
	 *
	 * @param string $_filename Nom du fichier d'origine (seule son extension compte)
	 * @param string $_path Fichier reçu
	 * @return string Extension en minuscules, point compris
	 * @throws Exception code 415 si l'extension est refusée, 413 si le fichier est trop gros
	 */
	public static function checkUploadedImage($_filename, $_path) {
		$extension = strtolower((string) strrchr((string) $_filename, '.'));
		if (!in_array($extension, self::IMAGE_EXTENSIONS, true)) {
			throw new Exception(__('Extension du fichier non valide (autorisé .jpg .png .gif .svg .webp) :', __FILE__) . ' ' . $extension, 415);
		}
		if (filesize($_path) > self::IMAGE_MAX_SIZE) {
			throw new Exception(__('Le fichier est trop gros (maximum 5Mo)', __FILE__), 413);
		}
		return $extension;
	}

    /**
     * Checks if attributes have changed between old and new values
     *
     * @param bool $_changed Current change status
     * @param array|mixed $_old Previous value
     * @param array|mixed $_new New value
     * @return bool True if values are different
     */
	public static function attrChanged($_changed, $_old, $_new) {
		if ($_changed) {
			return true;
		}
		if (is_array($_old)) {
			$_old = json_encode($_old);
		}
		if (is_array($_new)) {
			$_new = json_encode($_new);
		}
		return ($_old != $_new);
	}

    /**
     * Converts object(s) to array representation
     *
     * @param object[]|object|mixed $_object Object(s) to convert
     * @param bool $_noToArray Skip toArray() method if true
     * @return array<string, mixed>[]|array<string, mixed> Array representation
     * @throws ReflectionException
     */
	public static function o2a($_object, $_noToArray = false) {
		if (is_array($_object)) {
			$return = array();
			foreach ($_object as $object) {
				$return[] = self::o2a($object);
			}
			return $return;
		}
		$array = array();
		if (!is_object($_object)) {
			return $array;
		}
		if (!$_noToArray && method_exists($_object, 'toArray')) {
			return $_object->toArray();
		}
		$class = get_class($_object);
		if (!isset(self::$properties[$class])) {
			self::$properties[$class] = (new ReflectionClass($class))->getProperties();
		}
		foreach (self::$properties[$class] as $property) {
			$name = $property->getName();
			if ('_' !== $name[0]) {
				$method = 'get' . ucfirst($name);
				if (method_exists($_object, $method)) {
					$value = $_object->$method();
				} else {
					$property->setAccessible(true);
					$value = $property->getValue($_object);
					$property->setAccessible(false);
				}
				$array[$name] = ($value === null) ? null : is_json($value, $value);
			}
		}
		return $array;
	}

    /**
     * Populates object properties from array data
     *
     * @param object $_object Object to populate
     * @param iterable<string, mixed> $_data Source data
     * @return void
     */
	public static function a2o(&$_object, $_data) {
		if (is_array($_data)) {
			foreach ($_data as $key => $value) {
				$method = 'set' . ucfirst($key);
				if (method_exists($_object, $method)) {
					$function = new ReflectionMethod($_object, $method);
					$value = ($value === null) ? null : is_json($value, $value);
					if (is_array($value)) {
						if (in_array($function->getNumberOfRequiredParameters(), array(2, 3), true)) {
							foreach ($value as $arrayKey => $arrayValue) {
								if (is_array($arrayValue)) {
									if ($function->getNumberOfRequiredParameters() == 3) {
										foreach ($arrayValue as $arrayArraykey => $arrayArrayvalue) {
											$_object->$method($arrayKey, $arrayArraykey, $arrayArrayvalue);
										}
										continue;
									}
								}
								$_object->$method($arrayKey, $arrayValue);
							}
						} else {
							$_object->$method(json_encode($value, JSON_UNESCAPED_UNICODE));
						}
					} else {
						if ($function->getNumberOfRequiredParameters() < 2) {
							$_object->$method($value);
						}
					}
				}
			}
		}
	}

    /**
     * Processes JSON objects for class synchronization
     *
     * @param string $_class Target class name
     * @param array<array<string, mixed>>|string $_ajaxList New objects data
     * @param array|null $_dbList Existing objects
     * @param bool $_remove Remove missing objects
     * @return void
     * @throws Exception On invalid input
     */
	public static function processJsonObject($_class, $_ajaxList, $_dbList = null,$_remove = true) {
		if (!is_array($_ajaxList)) {
			if (is_json($_ajaxList)) {
				$_ajaxList = json_decode($_ajaxList, true);
			} else {
				throw new Exception('Invalid json : ' . print_r($_ajaxList, true));
			}
		}
		if (!is_array($_dbList)) {
			if (!class_exists($_class)) {
				throw new Exception('Invalid class : ' . $_class);
			}
			$_dbList = $_class::all();
		}

		$enableList = array();
		foreach ($_ajaxList as $ajaxObject) {
			$object = $_class::byId($ajaxObject['id']);
			if (!is_object($object)) {
				$object = new $_class();
			}
			self::a2o($object, $ajaxObject);
			$object->save();
			$enableList[$object->getId()] = true;
		}
		if($_remove){
			foreach ($_dbList as $dbObject) {
				if (!isset($enableList[$dbObject->getId()])) {
					$dbObject->remove();
				}
			}
		}
	}
    /**
     * Sets JSON attribute value(s)
     *
     * @param array<string, mixed>|string|mixed $_attr Current attributes
     * @param array<string, mixed>|string|int $_key Key to set or array of key/values
     * @param mixed|null $_value Value to set if key is string
     * @return array|bool|mixed Updated attributes
     */
	public static function setJsonAttr($_attr, $_key, $_value = null) {
		if ($_value === null && !is_array($_key)) {
			if (!is_array($_attr)) {
				$_attr = is_json($_attr, array());
			}
			unset($_attr[$_key]);
		} else {
			if (!is_array($_attr)) {
				$_attr = is_json($_attr, array());
			}
			if (is_array($_key)) {
				$_attr = array_merge($_attr, $_key);
			} else {
				$_attr[$_key] = $_value;
			}
		}
		return $_attr;
	}

    /**
     * Gets JSON attribute value(s)
     *
     * @param mixed $_attr Source attributes
     * @param string[]|string $_key Key(s) to retrieve
     * @param mixed $_default Default value if not found
     * @return array|bool|mixed|string Attribute value(s)
     */
	public static function getJsonAttr(&$_attr, $_key = '', $_default = '') {
		if (is_array($_attr)) {
			if ($_key == '') {
				return $_attr;
			}
		} else {
			if ($_key == '') {
				return is_json($_attr, array());
			}
			if (empty($_attr)) {
				if (is_array($_key)) {
					$return = array();
					foreach ($_key as $key) {
						$return[$key] = $_default;
					}
					return $return;
				}
				return $_default;
			}
			$_attr = json_decode($_attr, true);
		}
		if (is_array($_key)) {
			$return = array();
			foreach ($_key as $key) {
				$return[$key] = (isset($_attr[$key]) && $_attr[$key] !== '') ? $_attr[$key] : $_default;
			}
			return $return;
		}
		return (isset($_attr[$_key]) && $_attr[$_key] !== '') ? $_attr[$_key] : $_default;
	}

	/*     * ******************Encrypt/decrypt*************************** */

    /**
     * Gets encryption password from configuration
     *
     * @return false|string|null Encryption key
     * @throws Exception If key file cannot be read
     * @see config::genKey() For key generation
     */
	public static function getEncryptionPassword() {
		if (self::$jeedom_encryption == null) {
			if (!file_exists(__DIR__ . '/../../data/jeedom_encryption.key')) {
				file_put_contents(__DIR__ . '/../../data/jeedom_encryption.key', config::genKey());
			}
			self::$jeedom_encryption = file_get_contents(__DIR__ . '/../../data/jeedom_encryption.key');
		}
		return self::$jeedom_encryption;
	}

    /**
     * Encrypts plaintext using AES-256-CBC
     *
     * @param string $plaintext Text to encrypt
     * @param string|null $password Custom password (uses system key if null)
     * @return string|null Encrypted text prefixed with 'crypt:'
     * @throws Exception On encryption failure
     * @see self::getEncryptionPassword() For default key
     */
	public static function encrypt($plaintext, $password = null) {
		if ($plaintext === '') {
			return null;
		}
		if ($plaintext == '') {
			return $plaintext;
		}
		if (strpos($plaintext, 'crypt:') === 0) {
			return $plaintext;
		}
		if ($password == null) {
			$password = self::getEncryptionPassword();
		}
		$iv = openssl_random_pseudo_bytes(16);
		$ciphertext = openssl_encrypt($plaintext, "AES-256-CBC", hash('sha256', $password, true), OPENSSL_RAW_DATA, $iv);
		$hmac = hash_hmac('sha256', $ciphertext . $iv, hash('sha256', $password, true), true);
		return 'crypt:' . base64_encode($iv . $hmac . $ciphertext);
	}

    /**
     * Decrypts ciphertext using AES-256-CBC
     *
     * @param string $ciphertext Encrypted text
     * @param string|null $password Custom password (uses system key if null)
     * @return false|string|null Decrypted text
     * @throws Exception On decryption failure
     * @see self::getEncryptionPassword() For default key
     */
	public static function decrypt($ciphertext, $password = null) {
		if (empty($ciphertext)) {
			return null;
		}
		if ($password == null) {
			$password = self::getEncryptionPassword();
		}
		if (strpos($ciphertext, 'crypt:') !== 0) {
			return $ciphertext;
		}
		$ciphertext = base64_decode(substr($ciphertext, 6));
		if (!hash_equals(hash_hmac('sha256', substr($ciphertext, 48) . substr($ciphertext, 0, 16), hash('sha256', $password, true), true), substr($ciphertext, 16, 32))) return null;
		return openssl_decrypt(substr($ciphertext, 48), "AES-256-CBC", hash('sha256', $password, true), OPENSSL_RAW_DATA, substr($ciphertext, 0, 16));
	}

	/**
	 * This function allows asynchronous execution of any class function.
	 * A cron will be created to execute it immediately (by default) or at the given datetime.
	 * To pass arguments to your function, you should pass an array of values in $options
	 *
	 * @param string $class A class name
	 * @param string $method The method name
	 * @param array|null $options An array of options that will be passed to the cron
	 * @param string $datetime Any English textual datetime description that can be parsed by strtotime()
	 * @return void
	 *
	 * @throws InvalidArgumentException if $class::$method does not exist
	 */
	public static function executeAsync($class, $method, $options = null, $datetime = 'now') {
		if (!method_exists($class, $method)) {
			throw new InvalidArgumentException("Method provided for executeAsync does not exist: {$class}::{$method}");
		}

		$cron = new cron();
		$cron->setClass($class);
		$cron->setFunction($method);
		if (isset($options)) {
			$cron->setOption($options);
		}
		$cron->setOnce(1);
		$scheduleTime = strtotime($datetime);
		$cron->setSchedule(cron::convertDateToCron($scheduleTime));
		$cron->save();
		if ($scheduleTime <= strtotime('now')) {
			$cron->run();
		}
	}

	/**
	 * Removes from an HTML fragment everything that can execute code
	 * (script, iframe, on* attributes, javascript: links...) while keeping
	 * harmless formatting (b, span, br, img, a, font-awesome icons...).
	 * Used to display values coming from outside (SMS, messages, virtual...).
	 * A string without "<" is returned unchanged.
	 *
	 * @param mixed $_html HTML fragment
	 * @param string[]|null $_allowedTags Restrict the kept tags to this list (it can only narrow the default list), other tags are removed but their content is kept
	 * @return mixed Sanitized fragment (non string values are returned unchanged)
	 */
	public static function sanitizeHtml($_html, $_allowedTags = null) {
		if (!is_string($_html) || strpos($_html, '<') === false) {
			return $_html;
		}
		if (strpos($_html, '>') === false || !class_exists('DOMDocument', false)) {
			return htmlspecialchars($_html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
		}
		// libxml 2.9.10 (Debian 11) can discard text after a literal "<", even inside formatting.
		$_html = preg_replace('~<(?!/?[a-zA-Z]|[!?])~', '&lt;', $_html);
		$dropWithContent = array('script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'noscript', 'noembed', 'noframes', 'template', 'svg', 'math', 'link', 'meta', 'base', 'form', 'input', 'button', 'select', 'textarea', 'option', 'xmp', 'plaintext', 'title', 'head');
		$allowedTags = array('a', 'abbr', 'b', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'label', 'li', 'mark', 'ol', 'p', 'pre', 'q', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul');
		if (is_array($_allowedTags)) {
			$allowedTags = array_values(array_intersect($allowedTags, array_map('strtolower', $_allowedTags)));
		}
		$allowedAttributes = array('align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'class', 'color', 'colspan', 'face', 'height', 'href', 'rel', 'rowspan', 'size', 'src', 'style', 'target', 'title', 'valign', 'width');

		$previous = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$loaded = $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $_html . '</body></html>', LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		$body = ($loaded) ? $doc->getElementsByTagName('body')->item(0) : null;
		if ($body === null) {
			return htmlspecialchars($_html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
		}

		$clean = function ($_node) use (&$clean, $dropWithContent, $allowedTags, $allowedAttributes) {
			foreach (iterator_to_array($_node->childNodes, false) as $child) {
				if ($child->nodeType === XML_TEXT_NODE) {
					continue;
				}
				if ($child->nodeType !== XML_ELEMENT_NODE) {
					// comments, CDATA, processing instructions...
					$_node->removeChild($child);
					continue;
				}
				$tag = strtolower($child->nodeName);
				if (in_array($tag, $dropWithContent)) {
					$_node->removeChild($child);
					continue;
				}
				$clean($child);
				if (!in_array($tag, $allowedTags)) {
					// unknown tag: keep its (already cleaned) content
					while ($child->firstChild !== null) {
						$_node->insertBefore($child->firstChild, $child);
					}
					$_node->removeChild($child);
					continue;
				}
				foreach (iterator_to_array($child->attributes, false) as $attribute) {
					$name = $attribute->nodeName;
					$value = $attribute->nodeValue;
					$lname = strtolower($name);
					$keep = in_array($lname, $allowedAttributes);
					if ($keep && ($lname == 'href' || $lname == 'src')) {
						$url = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
						if (preg_match('/^([a-z][a-z0-9+.\-]*):/', $url, $matches)) {
							$keep = in_array($matches[1], array('http', 'https', 'mailto', 'tel'))
								|| ($lname == 'src' && preg_match('#^data:image/(png|gif|jpe?g|webp|bmp);#', $url));
						}
					}
					if ($keep && $lname == 'style') {
						$style = strtolower(preg_replace('/[\x00-\x20\x7f\\\\]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
						$keep = !preg_match('/expression\(|javascript:|vbscript:|-moz-binding|behavior:|@import/', $style);
					}
					if (!$keep) {
						$child->removeAttribute($name);
					}
				}
				if ($tag == 'a' && strtolower($child->getAttribute('target')) == '_blank') {
					$child->setAttribute('rel', 'noopener noreferrer');
				}
			}
		};
		$clean($body);

		$return = '';
		foreach ($body->childNodes as $child) {
			$return .= $doc->saveHTML($child);
		}
		return $return;
	}

	/*     * *********************Methode d'instance************************* */

	/*     * **********************Getteur Setteur*************************** */
}
