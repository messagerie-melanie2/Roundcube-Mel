<?php

/**
 * This class is used to have the version number of Roundcube Mél Webmail
 *
 * @author PNE Messagerie/Apitech
 */
class Version
{
  /**
   * Version number
   */
<<<<<<< HEAD
  const VERSION = '26.9';
=======
  const VERSION = '26.9.1';
>>>>>>> dwp-26.9.1

  /**
   * Build
   */
  const BUILD = '20260217090401';
}

// Afficher le numéro de version si demandé
if (isset($_GET['version'])) {
  echo "Version : " . Version::VERSION . " | Build : " . Version::BUILD;
}
