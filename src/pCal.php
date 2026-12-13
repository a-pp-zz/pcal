<?php
namespace AppZz\Http;
use DateTime;
use DateTimeImmutable;
use AppZz\Http\CurlClient;
use AppZz\Helpers\Arr;
use DiDom\Document as DomDoc;

/** Ебушки-воробушки */
use Eluceo\iCal\Domain\Entity\Calendar;
use Eluceo\iCal\Domain\ValueObject\SingleDay;
use Eluceo\iCal\Domain\ValueObject\MultiDay;
use Eluceo\iCal\Domain\ValueObject\Date as elDate;
use Eluceo\iCal\Domain\Entity\Event;
use Eluceo\iCal\Presentation\Factory\CalendarFactory;

/**
 * Производственный календарь
 *
 * @author CoolSwitcher
 * @copyright yoip.ru
 * @
 */
class pCal {

	private $_year = 2016;
	private $_dom;
	private $_url;
	private $_hash;
	private $_events;
	private $_output;
	private $_prodid;
	private $_all_events;

	private $_months = [
		1  => 'Января',
		2  => 'Февраля',
		3  => 'Марта',
		4  => 'Апреля',
		5  => 'Мая',
		6  => 'Июня',
		7  => 'Июля',
		8  => 'Августа',
		9  => 'Сентября',
		10 => 'Октября',
		11 => 'Ноября',
		12 => 'Декабря',
	];

	private $_events_bad_words = [
		'Это выходной день',
		'Это праздничный день',
		'Это рабочий день'
	];

	const CALENDAR_URL = 'http://calendar.yoip.ru/work/%04d-proizvodstvennyj-calendar.html';

	public function __construct ($year = 2016)
	{
		$this->_year   = $year;
		$this->_prodid = 'pCal-' . $this->_year;
		$this->_url    = sprintf (pCal::CALENDAR_URL, $this->_year);

		$content = $this->_get_content();

		if ($content) {
			$this->_hash = sha1 ($content);
			$this->_dom  = new DomDoc ($content);
			$this->_get_events();
		}
	}

	public function get_events ()
	{
		return $this->_events;
	}

	public function get_hash ()
	{
		return $this->_hash;
	}

	public function create ()
	{
		$ical = new Calendar ();

		foreach ($this->_events as $event) {
			$description = Arr::get($event, 'description');
			$title = Arr::get($event, 'title');
			$start = Arr::get($event, 'start');
			$end = Arr::get($event, 'end');

			if ( ! $title OR ! $start OR ! $end) {
				continue;
			}

			$event = new Event();

			if ($start == $end) {
				$first_day = new elDate(DateTimeImmutable::createFromFormat('Y-m-d', $start));
				$occurrence = new SingleDay($first_day);
			} else {
				$first_day = new elDate(DateTimeImmutable::createFromFormat('Y-m-d', $start));
				$last_day = new elDate(DateTimeImmutable::createFromFormat('Y-m-d', $end));
				$occurrence = new MultiDay($first_day, $last_day);
			}

			$event->setOccurrence($occurrence);
			$event->setSummary($title);

			if ( ! empty ($description)) {
				$event->setDescription($description);
			}

			$ical->addEvent ($event);
		}

		$componentFactory = new CalendarFactory();

		return $componentFactory->createCalendar($ical);
	}

	public function save ($file = FALSE)
	{
		if ( ! empty ($file)) {
			return file_put_contents ($file, $this->create());
		} else {
			header ('Content-Type: text/calendar; charset=utf-8');
			header ("ETag: \"{$this->_hash}\"", TRUE);
			header ('Cache-Control: max-age=0');
			header ('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
			header ('Content-Disposition: attachment; filename="'.strtolower($this->_prodid).'.ics"');
			echo $this->create();
			exit;
		}
	}

	private function _get_events ()
	{
		if ( ! $this->_dom) {
			return FALSE;
		}

		$calend = $this->_parse_calendar();
		$main   = $this->_parse_main_events();
		$long   = $this->_parse_long_events();

		$diff1 = array_diff_key($main, $long);
		$diff2 = array_diff_key($calend, $long);
		$this->_events = array_merge ($long, $diff1, $diff2, $main);

		usort ($this->_events, function ($b, $a) {
			return intval(strtotime ($b['start']) > strtotime($a['start']));
		});

		return $this->_events;
	}

	private function _get_content ()
	{
		$request = CurlClient::get($this->_url);
		$request->browser('chrome', 'mac');
		$request->accept('html', 'gzip');
		$response = $request->send();

		if ($response->get_status() === 200) {
			return $response->get_body();
		}

		return FALSE;
	}

	private function _detect_date ($text)
	{
		$months = '(' . implode ('|', $this->_months) . ')';
		$regex  = '#(\d{1,2})\s'.$months.'\s?(\d{4})?#iu';

		if (preg_match ($regex, $text, $matches)) {
			$month = trim ($matches[2]);
			$month = array_search($month, $this->_months);

			if ( ! $month) {
				return FALSE;
			}

			if ( ! isset ($matches[3])) {
				$matches[3] = $this->_year;
			}

			return sprintf ('%04d-%02d-%02d', $matches[3], $month, $matches[1]);
		}

		return FALSE;
	}

	private function _detect_date_span ($text)
	{
		$spans = explode ('/', $text);
		$start = Arr::get($spans, 0);
		$end   = Arr::get($spans, 1);

		if (!$start OR !$end) {
			return FALSE;
		}

		$start = $this->_detect_date(trim($start));
		$end = $this->_detect_date(trim($end));

		$m1 = (int) date ('n', strtotime($start));
		$m2 = (int) date ('n', strtotime($end));

		//Костыль для НГ
		if (($m1 === 12) AND ($m2 === 1)) {
			$start = date ('Y-m-d', strtotime($start . ' -1 year'));
		}

		return [$start, $end];
	}

	private function _format_date ($text)
	{
		$text = trim ($text);
		$regex  = '#(\d{4})\-(\d{2})\-(\d{2})#iu';

		if (preg_match ($regex, $text, $matches)) {
			$month = sprintf ('%d', trim ($matches[2]));
			$month = Arr::get($this->_months, $month);

			if ( ! $month) {
				return $text;
			}

			$date = sprintf('%d %s %04d', $matches[3], $month, $matches[1]);
			return str_replace($matches[1] . '-' . $matches[2] . '-' . $matches[3], $date, $text);
		}

		return $text;
	}

	public function _parse_calendar ()
	{
		$events = [];
		$elms = $this->_dom->find('div.col-12 table.table td.tt-hd');

		if (empty($elms)) {
			return false;
		}

		foreach ($elms as $elm) {
			$title = $elm->getAttribute('title');
			$title = html_entity_decode($title);
			$parts = explode ('.', $title);
			$parts = array_map('trim', $parts);

			if ($parts) {
				$event_title = $this->_format_date($parts[1]);

				if (in_array($event_title, $this->_events_bad_words)) {
					continue;
				}

				$date = $this->_detect_date($parts[0]);

				if ( ! $date) {
					continue;
				}

				if (preg_match('#(.*)\s\((.*)\)#iu', $event_title, $parts)) {
					$description = $parts[2];
					$event_title = $parts[1];
				} else {
					$description = '';
				}

				$events[$date] = ['title' => $event_title, 'start'=>$date, 'end'=>$date, 'description'=>$description];
			}
		}

		return $events;
	}

	public function _parse_main_events ()
	{
		$events = [];
		$elms = $this->_dom->find('div.col-8 table.table-condensed td.danger');

		if (empty($elms)) {
			return false;
		}

		foreach ($elms as $elm) {
			$date = html_entity_decode($elm->text());
			$title = $elm->parent()->find('td');

			if (isset ($title[1])) {
				$title = $title[1]->text();
			} else {
				$title = '';
			}

			$this->_all_events['main'][] = ['title'=>$title, 'date'=>$date];
			$date = $this->_detect_date($date);

			if ( ! $date) {
				continue;
			}

			$events[$date] = ['title'=>$title, 'start'=>$date, 'end'=>$date];
		}

		return $events;
	}

	public function _parse_long_events ()
	{
		$events = [];
		$elms = $this->_dom->find('div.col-10 table.table-condensed td.text-center');

		if (empty($elms)) {
			return false;
		}

		foreach ($elms as $elm) {

			$elm0 = $elm->parent()->find('td');
			$date = $title = '';
			$dates = [];

			if (isset($elm0[0])) {
				$date = $elm0[0]->text();
			}

			if (isset($elm0[2])) {
				$title = $elm0[2]->text();
			}

			if ($date) {
				$dates = $this->_detect_date_span($date);
			}

			if ($dates) {
				$events[$dates[0]] = ['title'=>$title . ' (длинные)', 'start'=>$dates[0], 'end'=>$dates[1]];
			}
		}

		return $events;
	}
}
