<?php

namespace Pv\InterfPaiement\Hub2 ;

class CompteMarchand extends \Pv\InterfPaiement\CompteMarchand
{
	public $ApiKey = "" ;
	public $MerchantId = "" ;
	/** Secret du webhook (whsec_…) */
	public $SecretWebhook = "" ;
}
