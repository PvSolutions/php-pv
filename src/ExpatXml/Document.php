<?php

namespace Pv\ExpatXml ;

class Document extends Node
{
	public $Path = "" ;
	public function RootNode()
	{
		if(count($this->ChildNodes) < 1)
			return false ;
		return $this->ChildNodes[0] ;
	}
	public function CreateNode()
	{
		return new Node() ;
	}
}