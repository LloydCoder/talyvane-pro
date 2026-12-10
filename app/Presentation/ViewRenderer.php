<?php
declare(strict_types=1);
namespace Talyvane\Presentation;
use InvalidArgumentException;
use Throwable;
final class ViewRenderer {
 private const PAGES=[
  'home'=>['title'=>'Maison Privé — A more considered way to connect','description'=>'Private companionship for dining, travel, cultural occasions and thoughtfully curated experiences.'],
  'services'=>['title'=>'Experiences — Maison Privé','description'=>'Explore considered companionship experiences for dining, travel, events and special occasions.'],
  'not-found'=>['title'=>'Page not found — Maison Privé','description'=>'The page you requested could not be found.']
 ];
 public function render(string $name): string {
  if(!isset(self::PAGES[$name]))throw new InvalidArgumentException('Unknown presentation view.');
  $pageTitle=self::PAGES[$name]['title'];$pageDescription=self::PAGES[$name]['description'];ob_start();
  try{require __DIR__.'/Views/layout.php';return (string)ob_get_clean();}
  catch(Throwable $exception){ob_end_clean();throw $exception;}
 }
}
