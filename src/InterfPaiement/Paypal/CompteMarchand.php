<?php

namespace Pv\InterfPaiement\Paypal ;

class CompteMarchand extends \Pv\InterfPaiement\CompteMarchand
{
	public $ClientId ;
	public $Secret ;
	/** Identifiant du webhook déclaré chez PayPal (vérification des notifications) */
	public $IdWebhook = "" ;
	public $Monnaie = "XOF" ;
	/** Obsolète : voir Paypal::$TauxConversion */
	public $TauxChange = 655.957 ;
}
