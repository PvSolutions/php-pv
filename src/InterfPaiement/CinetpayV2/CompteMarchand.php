<?php

namespace Pv\InterfPaiement\CinetpayV2 ;

class CompteMarchand extends \Pv\InterfPaiement\CompteMarchand
{
	public $ApiKey ;
	public $SiteId ;
	/** Clé secrète du site (contrôle du x-token des notifications) */
	public $SecretKey = "" ;
	public $Version = "V2" ;
	public $Langage = "fr" ;
}
