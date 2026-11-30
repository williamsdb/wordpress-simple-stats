<?php

/**
 * index.php
 *
 * Scan through all posts on a site and produce some basic stats on them.
 *
 * @author     Neil Thompson <neil@spokenlikeageek.com>
 * @license    https://www.gnu.org/licenses/gpl-3.0.en.html  GNU General Public License v3.0
 * @link       https://github.com/williamsdb/wordpress-post-stats GitHub Repository
 * @see        https://www.spokenlikeageek.com/2023/08/02/exporting-all-wordpress-posts-to-pdf/ Blog post
 * @version    1.1.0
 **
 */

// turn off reporting of notices
error_reporting(E_ALL & ~E_NOTICE);

// Set max execution time to unlimited
set_time_limit(0);

// Detect whether the script is running from the command line.
$isCli = PHP_SAPI === 'cli';

// Your WordPress site URL
$site_url = rtrim($isCli ? ($argv[1] ?? $_REQUEST['site'] ?? '') : ($_REQUEST['site'] ?? ''), '/');

// Your WordPress username and password or application password
$username = $isCli ? ($argv[2] ?? $_REQUEST['username'] ?? '') : ($_REQUEST['username'] ?? '');
$password = $isCli ? ($argv[3] ?? $_REQUEST['password'] ?? '') : ($_REQUEST['password'] ?? '');

function postsRequestFailed($message)
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }

    http_response_code(502);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message . PHP_EOL);
}

// API endpoint to retrieve posts
$api_url = $site_url . '/wp-json/wp/v2/';

// set pagination
$page = 1;
$postCount = 0;
$finished = 0;
$years = [];
$months = [];
$dow = [];
$tags = [];
$categories = [];
$monthsYear = [];
$dowYear = [];
$tagsYear = [];
$categoriesYear = [];
$yearYear = 0;
$today = new DateTimeImmutable('today');
$thisYear = (int) $today->format('Y');
$lastYear = $thisYear - 1;
$lastYearMonth = $today->setDate($lastYear, (int) $today->format('n'), 1);
$lastYearCutoff = $lastYearMonth->setDate(
    $lastYear,
    (int) $lastYearMonth->format('n'),
    min((int) $today->format('j'), (int) $lastYearMonth->format('t'))
);
$ytdCounts = [$thisYear => 0, $lastYear => 0];
$ytdCutoffs = [$thisYear => $today->format('Y-m-d'), $lastYear => $lastYearCutoff->format('Y-m-d')];
$ytdMonths = [$thisYear => [], $lastYear => []];
$ytdCategories = [$thisYear => [], $lastYear => []];
$activeWeeks = [];
$currentYearWeeks = [];
$calendarMonths = [];

while ($finished == 0) {

    // Initialize cURL session
    $offset = ($page - 1) * 10;
    $ch = curl_init($api_url . 'posts?_embed&order=asc&per_page=10&offset=' . $offset);

    // Set cURL options for authentication
    curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
    curl_setopt($ch, CURLOPT_USERPWD, $username . ':' . $password);

    // Set cURL option to return the response instead of outputting it directly
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    // if this is the first time through get the total number of posts to be processed
    if ($page == 1) {
        // this function is called by curl for each header received
        curl_setopt(
            $ch,
            CURLOPT_HEADERFUNCTION,
            function ($curl, $header) use (&$headers) {
                $len = strlen($header);
                $header = explode(':', $header, 2);
                if (count($header) < 2) // ignore invalid headers
                    return $len;

                $headers[strtolower(trim($header[0]))][] = trim($header[1]);

                return $len;
            }
        );
    }

    // Retry temporary server errors before processing any posts from this page.
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $headers = [];
        $response = curl_exec($ch);
        if ($response === false) {
            postsRequestFailed("Could not reach the WordPress posts API on page $page. " . curl_strerror(curl_errno($ch)) . '.');
        }

        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!in_array($status, [500, 502, 503, 504], true) || $attempt === 3) {
            break;
        }
        sleep($attempt);
    }

    $posts = json_decode($response, true);
    unset($ch);

    if ($status !== 200) {
        $hint = match ($status) {
            401, 403 => 'Check the WordPress username and Application Password, and confirm the site permits REST API access.',
            301, 302, 307, 308 => 'Use the final site URL shown in your browser, including https if the site redirects there.',
            404 => 'Check the site URL and confirm that /wp-json/wp/v2/posts is available.',
            429 => 'The site is limiting requests. Wait before trying again.',
            default => 'Check the WordPress server or hosting logs.',
        };
        $retryDetail = $attempt > 1 ? " Offset $offset. Attempted $attempt times." : '';
        postsRequestFailed("WordPress posts request failed on page $page (HTTP $status).$retryDetail $hint");
    }

    if (!is_array($posts) || !array_is_list($posts)) {
        postsRequestFailed("Expected a JSON list of WordPress posts on page $page.");
    }

    if ($page == 1) {
        $totalPosts = filter_var($headers['x-wp-total'][0] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);
        if ($totalPosts === false) {
            postsRequestFailed('The WordPress posts API did not return a valid X-WP-Total header.');
        }
    }

    if (!$posts && $postCount < $totalPosts) {
        postsRequestFailed("WordPress returned an empty page ($page) before all posts were retrieved.");
    }

    // Process the API response (in JSON format)
    if ($response) {
        // process this batch of posts
        $i = 0;
        while ($i < count($posts)) {
            $dateString = $posts[$i]['date']; // Example date in 'YYYY-MM-DD' format

            // Create a DateTime object from the string
            $date = new DateTime($dateString);
            $postYear = (int) $date->format('Y');
            $inYtd = isset($ytdCutoffs[$postYear]) && $date->format('Y-m-d') <= $ytdCutoffs[$postYear];
            $month = (int) $date->format('n');
            $calendarMonth = $date->format('Y-m');
            $calendarMonths[$calendarMonth] = ($calendarMonths[$calendarMonth] ?? 0) + 1;
            $week = $date->format('o-\WW');
            $activeWeeks[$week] = true;
            if ($inYtd) {
                $ytdCounts[$postYear]++;
                $ytdMonths[$postYear][$month] = ($ytdMonths[$postYear][$month] ?? 0) + 1;
                if ($postYear === $thisYear) {
                    $currentYearWeeks[$week] = true;
                }
            }

            // Extract the month name
            $monthName = $date->format('F'); // Full month name (e.g., January)

            // Extract the day of the week name
            $dayOfWeekName = $date->format('l'); // Full day name (e.g., Saturday)

            // Extract the year
            if (isset($years[substr($posts[$i]['date'], 0, 4)])) {
                $years[substr($posts[$i]['date'], 0, 4)]['count']++;
            } else {
                $years[substr($posts[$i]['date'], 0, 4)]['count'] = 1;
            }

            // Increment the count for last year
            if (substr($posts[$i]['date'], 0, 4) == $lastYear) {
                $yearYear++;
            }

            // Extract the month
            if (isset($months[$monthName])) {
                $months[$monthName]++;
            } else {
                $months[$monthName] = 1;
            }

            // Extract the month for last year
            if (isset($years[substr($posts[$i]['date'], 0, 4)]) && substr($posts[$i]['date'], 0, 4) == $lastYear) {
                if (isset($monthsYear[$monthName])) {
                    $monthsYear[$monthName]++;
                } else {
                    $monthsYear[$monthName] = 1;
                }
            }

            // Extract the day of the week
            if (isset($dow[$dayOfWeekName])) {
                $dow[$dayOfWeekName]++;
            } else {
                $dow[$dayOfWeekName] = 1;
            }

            // Extract the day of week for last year
            if (isset($years[substr($posts[$i]['date'], 0, 4)]) && substr($posts[$i]['date'], 0, 4) == $lastYear && isset($dow[$dayOfWeekName])) {
                if (isset($dowYear[$dayOfWeekName])) {
                    $dowYear[$dayOfWeekName]++;
                } else {
                    $dowYear[$dayOfWeekName] = 1;
                }
            }

            // grab any categories and tags
            $tax = $posts[$i]['_embedded']['wp:term'] ?? [];
            $postCategories = [];
            $j = 0;
            while ($j < count($tax)) {

                $tmp = $posts[$i]['_embedded']['wp:term'][$j];

                $k = 0;
                while ($k < count($tmp)) {

                    if ($posts[$i]['_embedded']['wp:term'][$j][$k]['taxonomy'] == 'category') {
                        $term = $tmp[$k];
                        $postCategories[$term['id'] ?? $term['name']] = $term['name'];
                        if (isset($categories[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']])) {
                            $categories[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']]++;
                        } else {
                            $categories[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']] = 1;
                        }
                        // Extract the categories for last year
                        if (isset($years[substr($posts[$i]['date'], 0, 4)]) && substr($posts[$i]['date'], 0, 4) == $lastYear && $posts[$i]['_embedded']['wp:term'][$j][$k]['taxonomy'] == 'category') {
                            if (isset($categoriesYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']])) {
                                $categoriesYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']]++;
                            } else {
                                $categoriesYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']] = 1;
                            }
                        }
                    } elseif ($posts[$i]['_embedded']['wp:term'][$j][$k]['taxonomy'] == 'post_tag') {
                        if (isset($tags[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']])) {
                            $tags[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']]++;
                        } else {
                            $tags[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']] = 1;
                        }
                        // Extract the tags for last year
                        if (isset($years[substr($posts[$i]['date'], 0, 4)]) && substr($posts[$i]['date'], 0, 4) == $lastYear && $posts[$i]['_embedded']['wp:term'][$j][$k]['taxonomy'] == 'post_tag') {
                            if (isset($tagsYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']])) {
                                $tagsYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']]++;
                            } else {
                                $tagsYear[$posts[$i]['_embedded']['wp:term'][$j][$k]['name']] = 1;
                            }
                        }
                    }
                    $k++;
                }

                $j++;
            }

            if ($inYtd) {
                foreach ($postCategories as $id => $name) {
                    $count = $ytdCategories[$postYear][$id]['count'] ?? 0;
                    $ytdCategories[$postYear][$id] = ['name' => $name, 'count' => $count + 1];
                }
            }
            $postCount++;

            $i++;
        }
    } else {
        echo 'No response from the API.';
    }

    // check to see if we have processed all posts we want
    if ($postCount >= $totalPosts) {
        $finished = 1;
    } else {
        $page++;
    }
}

// Define the desired order for sorting the days of the week and months
$dayOrder = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$monthOrder = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

// Custom comparison function for sorting days of the week
uksort($dow, function ($a, $b) use ($dayOrder) {
    return array_search($a, $dayOrder) - array_search($b, $dayOrder);
});
uksort($dowYear, function ($a, $b) use ($dayOrder) {
    return array_search($a, $dayOrder) - array_search($b, $dayOrder);
});

// Custom comparison function for sorting months
uksort($months, function ($a, $b) use ($monthOrder) {
    return array_search($a, $monthOrder) - array_search($b, $monthOrder);
});
uksort($monthsYear, function ($a, $b) use ($monthOrder) {
    return array_search($a, $monthOrder) - array_search($b, $monthOrder);
});

// Sort the tags array by value (count) in descending order
arsort($tags);
arsort($tagsYear);

// Extract the top 5 entries
$top5Tags = array_slice($tags, 0, 5, true);
$top5TagsYear = array_slice($tagsYear, 0, 5, true);

// sort the categories array by value (count) in descending order
arsort($categories);
arsort($categoriesYear);

// Extract the top 5 entries
$top5Categories = array_slice($categories, 0, 5, true);
$top5CategoriesYear = array_slice($categoriesYear, 0, 5, true);

$postsByYear = array_combine(array_keys($years), array_column($years, 'count'));

function reportEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function busiestPeriod(array $counts)
{
    return $counts ? array_search(max($counts), $counts) : '—';
}

function yearMetric(array $counts, callable $select)
{
    if (!$counts) {
        return ['—', null];
    }

    $count = $select($counts);
    return [$count, 'in ' . array_search($count, $counts)];
}

$ytdDifference = $ytdCounts[$thisYear] - $ytdCounts[$lastYear];
$ytdChange = $ytdDifference > 0 ? '+' . number_format($ytdDifference) : number_format($ytdDifference);
$ytdPercent = $ytdCounts[$lastYear]
    ? sprintf('%+.1f%%', 100 * $ytdDifference / $ytdCounts[$lastYear])
    : null;

$cumulative = [[$thisYear => 0, $lastYear => 0]];
for ($month = 1; $month <= (int) $today->format('n'); $month++) {
    foreach ([$thisYear, $lastYear] as $year) {
        $cumulative[$month][$year] = $cumulative[$month - 1][$year] + ($ytdMonths[$year][$month] ?? 0);
    }
}

$longestStreak = $streak = 0;
$nextWeek = null;
ksort($activeWeeks);
foreach (array_keys($activeWeeks) as $week) {
    $streak = $week === $nextWeek ? $streak + 1 : 1;
    $longestStreak = max($longestStreak, $streak);
    $nextWeek = (new DateTimeImmutable($week))->modify('+1 week')->format('o-\WW');
}

$recordMonth = busiestPeriod($calendarMonths);
$categoryGains = [];
if ($ytdCounts[$lastYear] && $ytdCounts[$thisYear]) {
    foreach ($ytdCategories[$thisYear] as $id => $category) {
        $currentShare = 100 * $category['count'] / $ytdCounts[$thisYear];
        $previousShare = 100 * ($ytdCategories[$lastYear][$id]['count'] ?? 0) / $ytdCounts[$lastYear];
        $gain = $currentShare - $previousShare;
        if (round($gain, 1) > 0) {
            $categoryGains[] = [$category['name'], $currentShare, $previousShare, $gain];
        }
    }
    usort($categoryGains, fn ($a, $b) => $b[3] <=> $a[3]);
    $categoryGains = array_slice($categoryGains, 0, 5);
}

$sections = [
    [
        'id' => 'year-to-date',
        'title' => 'Year to date',
        'metrics' => [
            ["Posts in $thisYear", $ytdCounts[$thisYear], '1 Jan – ' . $today->format('j M')],
            ["Posts in $lastYear", $ytdCounts[$lastYear], '1 Jan – ' . $lastYearCutoff->format('j M')],
            ['Change in posts', $ytdChange, $ytdPercent],
            ['Weeks with a post', count($currentYearWeeks), 'Weeks start on Monday'],
        ],
        'charts' => [],
        'rankings' => [],
    ],
    [
        'id' => 'latest-year',
        'title' => (string) $lastYear,
        'metrics' => [
            ['Posts published', $yearYear],
            ['Average per month', round($yearYear / 12, 1)],
            ['Busiest month', busiestPeriod($monthsYear)],
            ['Busiest weekday', busiestPeriod($dowYear)],
        ],
        'charts' => ['Posts by month' => $monthsYear, 'Posts by weekday' => $dowYear],
        'rankings' => ['Tags' => $top5TagsYear, 'Categories' => $top5CategoriesYear],
    ],
    [
        'id' => 'all-time',
        'title' => 'All time',
        'metrics' => [
            ['Most posts in a year', ...yearMetric($postsByYear, 'max')],
            ['Fewest posts in a year', ...yearMetric($postsByYear, 'min')],
            ['Busiest month', busiestPeriod($months)],
            ['Busiest weekday', busiestPeriod($dow)],
            ['Longest publishing streak', $longestStreak, 'Consecutive weeks with a post'],
            ['Busiest month on record', $calendarMonths ? (new DateTimeImmutable($recordMonth . '-01'))->format('M Y') : '—',
                $calendarMonths ? number_format($calendarMonths[$recordMonth]) . ' posts' : null],
        ],
        'charts' => ['Posts by year' => $postsByYear, 'Posts by month' => $months, 'Posts by weekday' => $dow],
        'rankings' => ['Tags' => $top5Tags, 'Categories' => $top5Categories],
    ],
];

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="Neil Thompson">
    <title>WordPress Post Stats</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #192b25;
            --muted: #526660;
            --line: #dce6df;
            --accent: #17684e;
            font: 100%/1.5 system-ui, sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f6f1; color: var(--ink); }
        a { color: var(--accent); text-underline-offset: .2em; }
        a:focus-visible { outline: 2px solid currentColor; outline-offset: 4px; }
        .report { width: min(76rem, 100% - 2rem); margin: clamp(1rem, 5vw, 4rem) auto 0; }
        .hero {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: end;
            gap: 1.5rem;
            padding: clamp(1.5rem, 5vw, 4rem);
            border-radius: 1.5rem;
            background: radial-gradient(ellipse at top right, #265e4d, transparent 70%), #112e26;
            color: #fff;
        }
        h1, h2, h3, p, dl, dd { margin: 0; }
        h1, h2 {
            font-family: Georgia, serif;
            font-weight: 400;
            letter-spacing: -.045em;
            line-height: 1.04;
        }
        h1 { font-size: clamp(2.7rem, 7vw, 5.5rem); margin-bottom: .7rem; }
        h2 { font-size: clamp(2.25rem, 5vw, 3.5rem); }
        h3 { font-size: 1.1rem; margin-bottom: 1rem; }
        .hero a { color: #c3e7d3; overflow-wrap: anywhere; }
        .total { border-left: 1px solid #649381; padding-left: 1.5rem; }
        .total dt { color: #c3e7d3; }
        .total dd { font-size: clamp(2rem, 5vw, 3.5rem); font-weight: 700; line-height: 1.15; }
        .periods { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; }
        .periods a {
            padding: .4rem .9rem;
            border: 1px solid var(--line);
            border-radius: 2rem;
            background: #fff;
            font-weight: 600;
        }
        section { margin-top: clamp(2rem, 5vw, 4rem); }
        .metrics, .panels { display: grid; gap: .85rem; margin-top: 1rem; }
        .metrics { grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr)); }
        .panels { grid-template-columns: repeat(auto-fit, minmax(min(100%, 24rem), 1fr)); }
        .panel {
            min-width: 0;
            padding: clamp(1rem, 2.5vw, 1.5rem);
            border: 1px solid var(--line);
            border-radius: 1rem;
            background: #fff;
        }
        .metric dt, .metric small, .empty, footer { color: var(--muted); }
        .metric dd { font-size: clamp(1.4rem, 3vw, 2rem); font-weight: 700; overflow-wrap: anywhere; }
        .metric small { display: block; font-size: .875rem; font-weight: 400; }
        .wide { grid-column: 1 / -1; }
        .chart { display: grid; gap: .55rem; padding: 0; margin: 0; list-style: none; }
        .chart li { display: grid; grid-template-columns: 6.5rem minmax(0, 1fr) auto; align-items: center; gap: .65rem; }
        .track { display: block; height: .7rem; background: #e7f0e9; border-radius: 1rem; }
        .bar { display: block; width: var(--share); height: 100%; background: #258260; border-radius: inherit; }
        .count { text-align: right; font-variant-numeric: tabular-nums; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th, td { padding: .6rem 0; border-bottom: 1px solid var(--line); }
        th { color: var(--muted); font-size: .875rem; }
        td:first-child { padding-right: 1rem; overflow-wrap: anywhere; }
        tbody tr:last-child td { border-bottom: 0; }
        .pace-chart { display: block; width: 100%; max-height: 22rem; }
        .pace-chart text { fill: var(--muted); font-size: 15px; }
        .pace-chart line { stroke: var(--line); }
        .pace-chart polyline { fill: none; stroke-width: 3; stroke-linejoin: round; }
        .pace-current { stroke: var(--accent); }
        .pace-previous { stroke: #65478d; stroke-dasharray: 7 5; }
        .pace-legend { display: flex; flex-wrap: wrap; gap: 1rem; margin-bottom: .5rem; }
        .pace-legend span::before {
            content: "";
            display: inline-block;
            width: 1.4rem;
            margin-right: .4rem;
            vertical-align: middle;
            border-top: 3px solid var(--accent);
        }
        .pace-legend span + span::before { border-top: 3px dashed #65478d; }
        summary { color: var(--accent); cursor: pointer; margin-top: .75rem; }
        footer { padding: 2rem 0; font-size: .875rem; }
        @media (max-width: 36rem) {
            .hero { grid-template-columns: 1fr; }
            .total { border-left: 0; border-top: 1px solid #649381; padding: 1rem 0 0; }
            .chart li { grid-template-columns: 5.4rem minmax(0, 1fr) auto; gap: .4rem; font-size: .875rem; }
        }
    </style>
</head>
<body>
<main class="report">
    <header class="hero">
        <div>
            <h1>WordPress Post Stats</h1>
            <a href="<?= reportEscape($site_url) ?>" target="_blank" rel="noopener"><?= reportEscape($site_url) ?></a>
        </div>
        <dl class="total">
            <dt>Total posts</dt>
            <dd><?= number_format($postCount) ?></dd>
        </dl>
    </header>

    <nav class="periods" aria-label="Report sections">
        <?php foreach ($sections as $section): ?>
            <a href="#<?= $section['id'] ?>"><?= $section['title'] ?></a>
        <?php endforeach; ?>
    </nav>

    <?php foreach ($sections as $section): ?>
        <section id="<?= $section['id'] ?>">
            <h2><?= $section['title'] ?></h2>
            <dl class="metrics">
                <?php foreach ($section['metrics'] as $metric): ?>
                    <div class="panel metric">
                        <dt><?= $metric[0] ?></dt>
                        <dd>
                            <?= reportEscape(is_int($metric[1]) ? number_format($metric[1]) : $metric[1]) ?>
                            <?php if (isset($metric[2])): ?>
                                <small><?= reportEscape($metric[2]) ?></small>
                            <?php endif; ?>
                        </dd>
                    </div>
                <?php endforeach; ?>
            </dl>

            <?php if ($section['id'] === 'year-to-date'): ?>
                <div class="panels">
                    <div class="panel wide">
                        <h3>Cumulative posts</h3>
                        <?php if (array_sum($ytdCounts)): ?>
                            <?php
                            $gridStep = (int) ceil(max($ytdCounts) / 4);
                            $monthCount = count($cumulative) - 1;
                            $lines = [$thisYear => [], $lastYear => []];
                            $monthLabels = [];
                            foreach ($cumulative as $month => $totals) {
                                foreach ($totals as $year => $count) {
                                    $x = 58 + 640 * $month / $monthCount;
                                    $y = 206 - 192 * $count / ($gridStep * 4);
                                    $lines[$year][] = round($x, 2) . ',' . round($y, 2);
                                }
                                $monthLabels[$month] = $month
                                    ? $today->setDate($thisYear, $month, 1)->format('M')
                                    : 'Start';
                            }
                            ?>
                            <p class="pace-legend"><span><?= $thisYear ?></span><span><?= $lastYear ?></span></p>
                            <svg class="pace-chart" viewBox="0 0 730 240" aria-hidden="true">
                                <?php for ($tick = 0; $tick <= 4; $tick++): ?>
                                    <?php $y = 206 - 48 * $tick; ?>
                                    <line x1="58" x2="698" y1="<?= $y ?>" y2="<?= $y ?>"/>
                                    <text x="50" y="<?= $y + 5 ?>" text-anchor="end"><?= number_format($gridStep * $tick) ?></text>
                                <?php endfor; ?>
                                <?php foreach ($monthLabels as $month => $label): ?>
                                    <text x="<?= round(58 + 640 * $month / $monthCount, 2) ?>" y="229" text-anchor="middle"><?= $label ?></text>
                                <?php endforeach; ?>
                                <polyline class="pace-previous" points="<?= implode(' ', $lines[$lastYear]) ?>"/>
                                <polyline class="pace-current" points="<?= implode(' ', $lines[$thisYear]) ?>"/>
                            </svg>
                            <details>
                                <summary>View cumulative totals by month</summary>
                                <table>
                                    <thead><tr><th scope="col">Month</th><th scope="col" class="count"><?= $thisYear ?></th><th scope="col" class="count"><?= $lastYear ?></th></tr></thead>
                                    <tbody>
                                        <?php for ($month = 1; $month <= $monthCount; $month++): ?>
                                            <tr>
                                                <th scope="row"><?= $monthLabels[$month] ?></th>
                                                <td class="count"><?= number_format($cumulative[$month][$thisYear]) ?></td>
                                                <td class="count"><?= number_format($cumulative[$month][$lastYear]) ?></td>
                                            </tr>
                                        <?php endfor; ?>
                                    </tbody>
                                </table>
                            </details>
                        <?php else: ?>
                            <p class="empty">No posts in either period.</p>
                        <?php endif; ?>
                    </div>
                    <div class="panel wide">
                        <h3>Categories gaining share</h3>
                        <?php if ($categoryGains): ?>
                            <table>
                                <thead><tr><th scope="col">Category</th><th scope="col" class="count"><?= $thisYear ?></th><th scope="col" class="count"><?= $lastYear ?></th><th scope="col" class="count">Change (pp)</th></tr></thead>
                                <tbody>
                                    <?php foreach ($categoryGains as [$name, $current, $previous, $gain]): ?>
                                        <tr>
                                            <td><?= reportEscape($name) ?></td>
                                            <td class="count"><?= number_format($current, 1) ?>%</td>
                                            <td class="count"><?= number_format($previous, 1) ?>%</td>
                                            <td class="count">+<?= number_format($gain, 1) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php elseif (!$ytdCounts[$thisYear] || !$ytdCounts[$lastYear]): ?>
                            <p class="empty">Category shares need posts in both periods.</p>
                        <?php else: ?>
                            <p class="empty">No category gained share over the same period last year.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="panels">
                <?php foreach ($section['charts'] as $title => $counts): ?>
                    <div class="panel<?= $title === 'Posts by year' ? ' wide' : '' ?>">
                        <h3><?= $title ?></h3>
                        <?php if ($counts): ?>
                            <?php $peak = max($counts); ?>
                            <ul class="chart" role="list">
                                <?php foreach ($counts as $label => $count): ?>
                                    <li>
                                        <span><?= reportEscape($label) ?></span>
                                        <span class="track" aria-hidden="true">
                                            <span class="bar" style="--share: <?= round(100 * $count / $peak, 2) ?>%"></span>
                                        </span>
                                        <span class="count"><?= number_format($count) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="empty">No posts in this period.</p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="panels">
                <?php foreach ($section['rankings'] as $label => $terms): ?>
                    <?php $path = $label === 'Tags' ? 'tag' : 'category'; ?>
                    <div class="panel">
                        <h3>Top 5 <?= strtolower($label) ?></h3>
                        <?php if ($terms): ?>
                            <table>
                                <thead>
                                    <tr>
                                        <th scope="col"><?= $path === 'tag' ? 'Tag' : 'Category' ?></th>
                                        <th scope="col" class="count">Posts</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($terms as $term => $count): ?>
                                        <tr>
                                            <td><a href="<?= reportEscape(rtrim($site_url, '/') . '/' . $path . '/' . rawurlencode($term)) ?>" target="_blank" rel="noopener"><?= reportEscape($term) ?></a></td>
                                            <td class="count"><?= number_format($count) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <p class="empty">No <?= strtolower($label) ?> in this period.</p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <footer>Built by <a href="https://neilthompson.me">Neil Thompson</a>.</footer>
</main>
</body>
</html>

<?php
if ($isCli) {
    $outputFileName = preg_replace('/^https?:\/\//i', '', rtrim($site_url, '/'));
    $outputFileName = preg_replace('/[^a-zA-Z0-9.-]+/', '-', $outputFileName);
    $outputFileName = trim($outputFileName, '-.');
    $outputFileName = $outputFileName !== '' ? $outputFileName : 'website';

    file_put_contents(__DIR__ . '/' . $outputFileName . '.html', ob_get_clean());
    exit;
}

ob_end_flush();
?>
