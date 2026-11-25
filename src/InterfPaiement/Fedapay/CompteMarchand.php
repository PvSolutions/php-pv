<?php

namespace Pv\InterfPaiement\Fedapay ;

class CompteMarchand extends \Pv\InterfPaiement\CompteMarchand
{
	/** Clé secrète de l'API (sk_sandbox_… ou sk_live_…) */
	public $CleSecrete = "" ;
	/** Secret du webhook (wh_…), propre à chaque point de réception */
	public $CleWebhook = "" ;
}
