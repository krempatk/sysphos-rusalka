<?php

declare(strict_types=1);

namespace App\Core;

use Nette;
use Nette\Application\Routers\RouteList;


final class RouterFactory
{
	use Nette\StaticClass;

	public static function createRouter(): RouteList
	{
		$router = new RouteList;
		// Přidáme nové pravidlo pro API, které explicitně směřuje na ApiPresenter.
		// Toto pravidlo musí být PŘED obecnějším pravidlem.
		$router->addRoute('api/<action>', 'Api:default');
		$router->addRoute('<presenter>/<action>[/<id>]', 'Sign:default');
		return $router;
	}
}
