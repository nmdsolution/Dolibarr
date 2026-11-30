<?php
/**
 * \defgroup   aiassistant     Module AiAssistant
 * \file       custom/aiassistant/core/modules/modAiAssistant.class.php
 * \ingroup    aiassistant
 * \brief      Description and activation file for module AiAssistant (assistant IA Gemini connecté à la base Dolibarr, lecture seule)
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 *  Description and activation class for module AiAssistant
 */
class modAiAssistant extends DolibarrModules
{
	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;
		$this->db = $db;

		$this->numero = 500004;
		$this->rights_class = 'aiassistant';
		$this->family = "other";
		$this->module_position = '92';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "AiAssistantDescription";
		$this->descriptionlong = "AiAssistantDescriptionLong";
		$this->editor_name = 'Custom';
		$this->editor_url = '';
		$this->version = '1.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-robot';

		$this->module_parts = array(
			'triggers' => 0, 'login' => 0, 'substitutions' => 0, 'menus' => 0, 'tpl' => 0,
			'barcode' => 0, 'models' => 0, 'printing' => 0, 'theme' => 0,
			'css' => array(), 'js' => array(), 'hooks' => array(), 'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@aiassistant');
		$this->hidden = false;
		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("aiassistant@aiassistant");
		$this->phpmin = array(7, 0);
		$this->need_dolibarr_version = array(15, 0);
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		$this->const = array(
			0 => array('AIASSISTANT_GEMINI_MODEL', 'chaine', 'gemini-2.5-flash', 'Modèle Gemini utilisé par l\'assistant', 0, 'current', 0),
			1 => array('AIASSISTANT_MAX_ROWS', 'chaine', '200', 'Nombre maximum de lignes renvoyées à l\'IA par requête', 0, 'current', 0),
		);

		if (!isset($conf->aiassistant) || !isset($conf->aiassistant->enabled)) {
			$conf->aiassistant = new stdClass();
			$conf->aiassistant->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Permission : désactivée par défaut (les administrateurs l'ont toujours). L'IA lit toute la base,
		// donc à n'accorder qu'aux utilisateurs autorisés à voir toutes les données.
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Use the AI assistant (reads all database data)';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'use';
		$r++;

		$this->menu = array();
		$this->menu[0] = array(
			'fk_menu' => 'fk_mainmenu=tools',
			'type' => 'left',
			'titre' => 'AiAssistantMenu',
			'mainmenu' => 'tools',
			'leftmenu' => 'aiassistant',
			'url' => '/aiassistant/index.php',
			'langs' => 'aiassistant@aiassistant',
			'position' => 300,
			'enabled' => '$conf->aiassistant->enabled',
			'perms' => '$user->admin || $user->rights->aiassistant->use',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param string $options Options when enabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		return $this->_init(array(), $options);
	}

	/**
	 * Function called when module is disabled.
	 *
	 * @param string $options Options when disabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
