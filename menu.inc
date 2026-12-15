<?php
// One entry per menu, as FPP's plugin guidelines ask.
$menuEntries = Array(
    Array(
        'text' => 'CarolSync',
        'type' => 'status',
        'page' => 'status.php',
        'wrap' => 1
    ),
    Array(
        'text' => 'CarolSync',
        'type' => 'content',
        'page' => 'setup.php',
        'wrap' => 1
    )
);

foreach ($menuEntries as $entry) {
    if ($entry['type'] != $menu) {
        continue;
    }
    printf("<li><a href='plugin.php?plugin=%s&amp;page=%s'>%s</a></li>\n",
        htmlspecialchars($plugin, ENT_QUOTES), htmlspecialchars($entry['page'], ENT_QUOTES),
        htmlspecialchars($entry['text'], ENT_QUOTES));
}
