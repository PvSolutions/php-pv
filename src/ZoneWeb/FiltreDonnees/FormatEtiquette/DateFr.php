<?php

namespace Pv\ZoneWeb\FiltreDonnees\FormatEtiquette ;

class DateFr extends \Pv\ZoneWeb\FiltreDonnees\FormatEtiquette\FormatEtiquette
{
	public function Applique($valeur, & $filtre)
	{
		return \Pv\Misc::date_fr($valeur) ;
	}
}