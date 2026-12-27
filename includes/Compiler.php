<?php
namespace HOAPLUGIN\Cal;

use RRule\RRule;
use DateTime;

class Compiler {
    private $prefix;
    private $json_path;
    
    public function __construct($prefix = null, $json_path = null) {
        global $wpdb;
        $this->prefix = $prefix ?: $wpdb->prefix;

        // Use the passed path (Regression test mode) or the DB option (production mode)
        if ($json_path) {
            $this->json_path = $json_path;
        } else {
            // 2. Otherwise, check the DB option or use the WP default
            $upload_dir = wp_upload_dir();
            $this->json_path = \hoa_calendar_data_path();   // private file name, see core-bootstrap.php
        }
    }

    /**
     * Main entry point: Orchestrates the bake process.
     */
    public function bake() {
        global $wpdb;
        $table = $this->prefix . 'hoaplugin_events';
        $cat_table = $this->prefix . 'hoaplugin_categories';
        $loc_table = $this->prefix . 'hoaplugin_locations';

        // ---  Sync PHP with WordPress Timezone Settings ---
        $tz_string = get_option('timezone_string');
        if ($tz_string) {
            date_default_timezone_set($tz_string);
        } else {
            // Fallback for sites using Manual Offsets (e.g., UTC-7)
            $offset = get_option('gmt_offset');
            $tz_string = timezone_name_from_abbr('', $offset * 3600, false);
            if ($tz_string) date_default_timezone_set($tz_string);
        }

        // 1. Setup Environment & Range
        $past_months   = get_option('hoa_cal_past_months', 1);
        $future_months = get_option('hoa_cal_future_months', 12);

        $range_start = date('Y-m-01', strtotime("-{$past_months} months"));
        $range_end   = date('Y-m-t',  strtotime("+{$future_months} months"));

        $upload_dir   = wp_upload_dir();

        // 2. Fetch Category Icons
        $cat_table = $this->prefix . 'hoaplugin_categories';
        // We grab all categories. Even if svg_path is empty, we want the ID
        // so the JS doesn't crash looking for an undefined index.
        $categories = $wpdb->get_results("SELECT id, svg_path FROM $cat_table");

        $icon_library = [];
        foreach ($categories as $cat) {
            // Only add to the library if there is actually an SVG string
            if (!empty($cat->svg_path)) {
                $icon_library[$cat->id] = $cat->svg_path;
            }
        }
        // Log this to the PHP error log so you can verify the 'bake' is working
        error_log("HOAPLUGIN BAKE: Icon Library built with " . count($icon_library) . " icons.");

        // 3. Fetch Root Events & Lineage Map
        // We only start with 'active' roots.
        $repo = new Repository($this->prefix);
        $roots = $repo->get_active_roots();
        $lineage_map = $this->build_lineage_map();

        $final_manifest = [];

        // 4. The Processing Loop
        foreach ($roots as $event) {
            if (!empty($event->rrule)) {
                // Series Logic (The Merge-Sort Stream)
                $instances = $this->compile_event_lineage($event, $lineage_map, $range_start, $range_end);
                $final_manifest = array_merge($final_manifest, $instances);
            } else {
                // Single Event Logic (Atomic move/cancel check)
                $single = $this->process_single_root($event, $lineage_map);
                if ($single) {
                    $final_manifest[] = $single;
                }
            }
        }
        error_log("HOAPLUGIN BAKE: Final manifest has " . count($final_manifest) . " instances.");

        // 5. Final Chronological Sort
        usort($final_manifest, function($a, $b) {
            return strcmp($a['sort_key'], $b['sort_key']);
        });

        // 6. Add an instance id
        $counter = 0;
        foreach ($final_manifest as &$instance) {
            $instance['instance_id'] = $counter++;
        }


        // 7. Save to Disk with Lock
        $final_output = [
            'icons'  => $icon_library,
            'events' => $final_manifest
        ];

        $dir = dirname($this->json_path);
        if (!file_exists($dir)) wp_mkdir_p($dir);


        return file_put_contents($this->json_path, json_encode($final_output, JSON_PRETTY_PRINT), LOCK_EX);
    }

    // build a map of a parent and associated holes, moves, and pivots in time order.
    private function build_lineage_map() {
        // Fetch all exceptions (anything with a parent_id)
        $repo = new Repository($this->prefix);
        $results = $repo->get_lineage_exceptions();

        $map = [];
        foreach ($results as $row) {
            $row->start_dt = new \DateTime($row->start_datetime);
            $map[$row->parent_id][] = $row;
        }
        return $map;
    }


    // Bake a non-repeating event
    private function process_single_root($event, $lineage_map) {
        $start_dt = new \DateTime($event->start_datetime);
        $end_dt   = new \DateTime($event->end_datetime);

        // Get the range boundaries from the bake() scope or re-calculate
        $past_months   = get_option('hoa_cal_past_months', 1);
        $future_months = get_option('hoa_cal_future_months', 12);
        $range_start   = new \DateTime(date('Y-m-01', strtotime("-{$past_months} months")));
        $range_end     = new \DateTime(date('Y-m-t',  strtotime("+{$future_months} months")));

        // Range Check: Only include if the event falls within our active window
        if ($start_dt < $range_start || $start_dt > $range_end) {
            return null;
        }
        return $this->format_instance(
                $event, 
                $start_dt,
                $end_dt,
                null,
                null);
    }

    // Bake a master's linage
    // Note, only called if the master's rrule is not empty.
    public function compile_event_lineage($master, $lineage_map, $range_start, $range_end) {
        $instances = [];
        $range_start_dt = new \DateTime($range_start . ' 00:00:00');
        $range_end_dt   = new \DateTime($range_end . ' 23:59:59');

        // 1. Initial State (The "Era" Metadata)
        $master_id = $master->id;
        $anchor = new \DateTime($master->start_datetime);
        $end = new \DateTime($master->end_datetime);
        $duration = $end->getTimestamp() - $anchor->getTimestamp();
        $pivot_id = $master->id; 

        $rrule = $this->newRRule($master->rrule, $anchor);
        $results = $rrule->getOccurrencesAfter($range_start_dt, true, 1);
        $cursor = !empty($results) ? $results[0] : null;

        $queue = $lineage_map[$master_id] ?? [];

        while ($cursor && $cursor <= $range_end_dt) {
            $next_peek = !empty($queue) ? $queue[0] : null;
        
            // --- STEP A: OVERRIDE DETECTION ---
            if ($next_peek && $next_peek->start_dt->format('Y-m-d') <= $cursor->format('Y-m-d')) {
                $exception = array_shift($queue); // Consume the exception

                // CASE: PIVOT (New Era begins)
                if (!empty($exception->rrule)) {
                    $pivot_start = new \DateTime($exception->start_datetime);
                    $pivot_end   = new \DateTime($exception->end_datetime);
                    $duration = $pivot_end->getTimestamp() - $pivot_start->getTimestamp();
                    $anchor = clone $pivot_start;
                    $rrule = $this->newRRule($exception->rrule, $anchor);
                    $pivot_id = $exception->id;

                    // Jump the cursor to the first valid date of this new rule
                    $results = $rrule->getOccurrencesAfter($anchor, true, 1);
                    $cursor = !empty($results) ? $results[0] : null;
                    continue; 
                }

                // CASE: HOLE (Single instance cancellation)
                if ($exception->status === 'cancelled') {
                    $results = $rrule->getOccurrencesAfter($cursor, false, 1);
                    $cursor = !empty($results) ? $results[0] : null;
                    continue;
                }

                // CASE: MOVE (Single instance rescheduling)
                $exception_start = new \DateTime($exception->start_datetime);
                $exception_end   = new \DateTime($exception->end_datetime);
                if ($exception_start >= $range_start_dt) {
                    $instances[] = $this->format_instance(
                        $master, 
                        $exception_start, 
                        $exception_end, 
                        $pivot_id,
                        $exception->id,
                    );
                }
                continue;
            }

            // --- STEP B: STANDARD INSTANCE ---
            if ($cursor >= $range_start_dt) {
                $instance_end = clone $cursor;
                $instance_end->modify("+$duration seconds");
            
                // Here, format_instance uses the metadata from the Master or the last Pivot
                $instances[] = $this->format_instance(
                    $master, 
                    $cursor,        // start date/time
                    $instance_end,  // end date/time
                    $pivot_id,
                    null);
            }
            $results = $rrule->getOccurrencesAfter($cursor, false, 1);
            $cursor = !empty($results) ? $results[0] : null;
        }

        return $instances;
    }


    private function newRRule($rrule_str, $anchor) {
        // 1. Clean the string to get JUST the parts (FREQ=WEEKLY;BYDAY=MO...)
        $clean_rule = trim(str_ireplace('RRULE:', '', $rrule_str));
        $start_day_setting = get_option('hoa_start_day', '0');
        $wkst = ($start_day_setting === '1') ? 'WKST=MO' : 'WKST=SU';

        if (strpos($clean_rule, 'WKST=') === false) {
            $clean_rule .= ';' . $wkst;
        }
    
        // 2. Parse the semicolon string into a PHP array
        $parts = [];
        foreach (explode(';', $clean_rule) as $pair) {
            if (strpos($pair, '=') !== false) {
                list($key, $value) = explode('=', $pair);
                $parts[trim($key)] = trim($value);
            }
        }

        // 3. Add the anchor (DTSTART) to the array
        $parts['DTSTART'] = $anchor; 

        try {
            // Passing an array is 100% immune to newline/prefix issues
            return new \RRule\RRule($parts);
        } catch (\Exception $e) {
            error_log("HOAPLUGIN CRITICAL: RRule Array Parse Failed: " . $e->getMessage());
            return new \RRule\RRule(['COUNT' => 1, 'DTSTART' => $anchor]);
        }
    }

    // $master: This is always the original root record (ID from the database, that has
    // no parent_id). It provides the default Title, Description, Category, and Color. 
    // Even if you are 5 pivots deep, this is the "Grandparent" that owns the lineage.
    //
    // $start_ts and end_ts:  The start and end date and time for the instance.
    // 
    // $override: (The Specific Instruction): This is the record from your lineage_map. 
    // It is either a Pivot (Active + RRule) or a Move (Active + No RRule). If this 
    // exists, it "talks over" the Master for title.
    //
    private function format_instance($master, $start_dt, $end_dt, $pivot_id = null, $move_id = null) {

        if (!($start_dt instanceof \DateTime) || !($end_dt instanceof \DateTime)) {
            error_log("HOAPLUGIN COMPILE: format_instance() received invalid object.");
            return [];
        }
        $title =  $master->title;
        $time_format = get_option('hoa_time_format', '12hr');
        $php_time_str = ($time_format === '24hr') ? 'H:i' : 'g:i A';

        $instance = [
            'id'           => $master->id,
            'pivot_id'     => $pivot_id,
            'title'        => $title,
            'location'     => $master->location_name ?? 'Lodge',
            'location_id'  => $master->location_id,
            'cat_color'    => $master->color_hex ?? '#eeeeee',
            'category_id'  => $master->category_id,

            'date'         => $start_dt->format('Y-m-d'),  //YYYY-MM-DD
            'start_time'   => $start_dt->format('H:i'),    // Always 24hr for internal JS/Math
            'end_time'     => $end_dt->format('H:i'),      // Always 24hr for internal JS/Math
            'start_fmt'    => $start_dt->format($php_time_str),
            'end_fmt'      => $end_dt->format($php_time_str),
            'sort_key'     => $start_dt->format('Y-m-d H:i:s'), // YYYY-MM-DD HH:MM:SS

            'status'       => $master->status ?? 'active',
            'is_ticketed'  => $master->is_ticketed,
            'flyer_url'    => $master->flyer_url,
            'description'  => $master->content,
        ];

        // --- Include only if not empty, reduce JSON file size ---
        if (!empty($master->visibility) && $master->visibility != 'public') {
            $instance['visibility'] = $master->visibility;
        }
        if (!empty($master->cost)) {
            $instance['cost'] = $master->cost;
        }
        if (!empty($master->owner_email)) {
            $instance['owner_email'] = $master->owner_email;
        }
    
        if (!empty($master->setup_notes)) {
            $instance['setup_notes'] = $master->setup_notes;
        }
        if ($move_id) {
            $instance['move_id'] = $move_id;
        }
        if (empty($master->rrule)) {
            $instance['single'] = true;
        }

        return $instance;
    }

}
