<?php

namespace Pv\ZoneWeb\FiltreDonnees\CorrecteurValeur ;

class DecodeeHtml extends \Pv\ZoneWeb\FiltreDonnees\CorrecteurValeur\Correcteur
{
	public function Applique($valeur, & $filtre)
	{
		return htmlspecialchars_decode($valeur) ;
	}
}
