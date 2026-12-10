<?php
declare(strict_types=1);
use Talyvane\Presentation\ViewRenderer;
return [
 'renders a semantic Maison Prive homepage without public pricing'=>static function():void{$html=(new ViewRenderer())->render('home');foreach(['<main id="main">','<h1','MAISON PRIVÉ','Explore Experiences','id="our-approach"','id="private-access"','name="robots"'] as $needle)if(!str_contains($html,$needle))throw new RuntimeException('Homepage missing required content: '.$needle);if(preg_match('/(?:\$|€|£)\s?\d/',$html)===1)throw new RuntimeException('Public pricing must not appear on the homepage.');},
 'renders all nine approved service categories'=>static function():void{$html=html_entity_decode((new ViewRenderer())->render('services'),ENT_QUOTES|ENT_HTML5,'UTF-8');$categories=['Dinner Dates & Fine Dining','Travel Companionship','VIP Events & Social Occasions','Extended Bookings','Date-to-Date Companionship','Personal & Local Guide Services','Birthday & Special Celebrations','Private & VIP Experiences','Customized Requests'];foreach($categories as $category)if(!str_contains($html,$category))throw new RuntimeException('Services page missing category: '.$category);if(preg_match('/(?:\$|€|£)\s?\d/',$html)===1)throw new RuntimeException('Public pricing must not appear on services page.');},
 'rejects unknown view names'=>static function():void{try{(new ViewRenderer())->render('../config');}catch(InvalidArgumentException){return;}throw new RuntimeException('Unregistered view name accepted.');}
];
