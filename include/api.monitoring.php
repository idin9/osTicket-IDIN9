<?php
/*********************************************************************
    api.monitoring.php

    Read-only monitoring / metrics API for Grafana, Prometheus and
    other monitoring systems.

    Endpoints (require an API key with the "Can Read Tickets" permission):

        GET /api/metrics          Prometheus text exposition format
                                  (scrape with Prometheus / Grafana Agent
                                   / VictoriaMetrics, ...)

        GET /api/metrics.json     JSON snapshot for the Grafana Infinity
                                  data source (stat panels, tables and
                                  time series with auto refresh)

    Supported authentication:
        X-API-Key: <key>                       (default osTicket way)
        Authorization: Bearer <key>
        Authorization: Basic base64(<key>:x)   (username = API key)

    Copyright (c) 2026 osTicket-IDIN9
    Released under the GNU General Public License WITHOUT ANY WARRANTY.
    See LICENSE.TXT for details.

    vim: expandtab sw=4 ts=4 sts=4:
**********************************************************************/

include_once INCLUDE_DIR.'class.api.php';
include_once INCLUDE_DIR.'class.ticket.php';

class MonitoringApiController extends ApiController {

    /**
     * The default look-back window (days) used for the "opened per day"
     * series returned in the JSON snapshot.
     */
    const DEFAULT_DAYS = 30;

    /**
     * Default number of tickets returned in the JSON ticket list.
     */
    const DEFAULT_LIMIT = 200;

    /**
     * Resolve the API key from the standard osTicket header, but also
     * accept HTTP Basic (username = API key) and bearer authentication so
     * that clients which only speak those (Prometheus scrape_configs,
     * Grafana Infinity, curl -u, ...) can scrape this endpoint too.
     */
    protected function getApiKey() {
        if ($key = parent::getApiKey())
            return $key;

        foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $h) {
            if (empty($_SERVER[$h]))
                continue;
            $auth = $_SERVER[$h];
            if (preg_match('/^\s*Bearer\s+(\S+)/i', $auth, $m))
                return $m[1];
            if (preg_match('/^\s*Basic\s+(\S+)/i', $auth, $m)) {
                if (($pair = base64_decode($m[1], true)) !== false
                        && strpos($pair, ':') !== false)
                    return explode(':', $pair, 2)[0];
            }
        }

        // Credentials forwarded by Apache / mod_php
        if (!empty($_SERVER['PHP_AUTH_USER']))
            return $_SERVER['PHP_AUTH_USER'];

        return null;
    }

    /**
     * Metrics are read-only: a key with the read tickets permission is
     * enough. No staff mapping is required.
     */
    protected function requireReadPermission() {
        if (!($key = $this->requireApiKey()))
            return false;
        if (!$key->canReadTickets())
            $this->exerr(401, __('API key not authorized'));
        return $key;
    }

    /**
     * GET /api/metrics
     *
     * Prometheus text exposition format. Scrape interval is up to the
     * scraper (Grafana / Prometheus `scrape_interval`); responses are
     * never cached.
     */
    function prometheus() {
        $this->requireReadPermission();

        $data = $this->collect(self::DEFAULT_DAYS, 'none', 0);
        if (!headers_sent())
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        Http::response(200, $this->toPrometheus($data),
            'text/plain; version=0.0.4', '');
    }

    /**
     * GET /api/metrics.json
     *
     * JSON snapshot with all counters/gauges plus an optional ticket
     * list. Query parameters:
     *
     *   days   = 1..90   length of the "opened per day" series (30)
     *   limit  = 1..1000 max rows in the ticket list (200)
     *   list   = in_progress | all_open | none
     */
    function snapshot() {
        $this->requireReadPermission();

        $days = isset($_GET['days']) ? (int)$_GET['days'] : self::DEFAULT_DAYS;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : self::DEFAULT_LIMIT;
        $list = isset($_GET['list']) ? strtolower($_GET['list']) : 'in_progress';

        $days = min(max($days, 1), 90);
        $limit = min(max($limit, 0), 1000);
        if (!in_array($list, array('in_progress', 'all_open', 'none')))
            $list = 'in_progress';

        $data = $this->collect($days, $list, $limit);
        $data['days'] = $days;
        $data['list'] = $list;

        if (!headers_sent())
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        Http::response(200, json_encode($data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'application/json', '');
    }

    /**
     * Gather every metric with a handful of aggregate queries. The
     * endpoint is polled frequently, so everything is computed with SQL
     * aggregates instead of hydrating ORM objects.
     */
    protected function collect($days, $list, $limit) {
        $now = $this->scalar('SELECT NOW() AS now') ?: date('Y-m-d H:i:s');

        // Tickets per status state
        $byState = array();
        $res = $this->query(
            'SELECT s.state AS state, COUNT(*) AS cnt'
            .' FROM '.TICKET_TABLE.' t'
            .' JOIN '.TICKET_STATUS_TABLE.' s ON s.id = t.status_id'
            .' GROUP BY s.state');
        while ($row = db_fetch_array($res)) {
            $state = $row['state'] ?: 'unknown';
            $byState[$state] = (isset($byState[$state]) ? $byState[$state] : 0)
                + (int)$row['cnt'];
        }

        // Tickets created (all time and in rolling windows)
        $opened = $this->row(
            'SELECT COUNT(*) AS total,'
            .' SUM(t.created >= CURDATE()) AS today,'
            .' SUM(t.created >= (NOW() - INTERVAL 1 DAY)) AS d1,'
            .' SUM(t.created >= (NOW() - INTERVAL 7 DAY)) AS d7'
            .' FROM '.TICKET_TABLE.' t');

        // Due date / assignment metrics for tickets still in flight
        // (anything that is neither resolved nor closed)
        $due = "COALESCE(t.duedate, t.est_duedate)";
        $flight = $this->row(
            'SELECT'
            ." SUM($due IS NOT NULL AND $due > NOW()"
            ."     AND $due <= (NOW() + INTERVAL 7 DAY)) AS due_in_7d,"
            ." SUM($due IS NOT NULL AND $due <= NOW()) AS overdue,"
            ." SUM($due IS NULL) AS no_due,"
            .' SUM(t.isoverdue = 1) AS overdue_flagged,'
            .' SUM(t.staff_id = 0 AND t.team_id = 0) AS unassigned'
            .' FROM '.TICKET_TABLE.' t'
            .' JOIN '.TICKET_STATUS_TABLE.' s ON s.id = t.status_id'
            .' WHERE s.state NOT IN (\'closed\', \'resolved\')');

        // Aggregate queries always return a row, but be defensive about
        // the individual columns being NULL (no tickets at all yet)
        $opened += array('total' => 0, 'today' => 0, 'd1' => 0, 'd7' => 0);
        $flight += array('due_in_7d' => 0, 'overdue' => 0, 'no_due' => 0,
            'overdue_flagged' => 0, 'unassigned' => 0);

        $active = (isset($byState['open']) ? $byState['open'] : 0)
            + (isset($byState['pending']) ? $byState['pending'] : 0);

        $metrics = array(
            'tickets_opened_total' => (int)$opened['total'],
            'tickets_opened_today' => (int)$opened['today'],
            'tickets_opened_24h' => (int)$opened['d1'],
            'tickets_opened_7d' => (int)$opened['d7'],
            'tickets_open' => isset($byState['open']) ? (int)$byState['open'] : 0,
            'tickets_pending' => isset($byState['pending']) ? (int)$byState['pending'] : 0,
            'tickets_resolved' => isset($byState['resolved']) ? (int)$byState['resolved'] : 0,
            'tickets_closed' => isset($byState['closed']) ? (int)$byState['closed'] : 0,
            'tickets_active' => $active,
            'tickets_in_progress' => isset($byState['open']) ? (int)$byState['open'] : 0,
            'tickets_unassigned' => (int)$flight['unassigned'],
            'tickets_due_in_7_days' => (int)$flight['due_in_7d'],
            'tickets_overdue' => (int)$flight['overdue'],
            'tickets_overdue_flagged' => (int)$flight['overdue_flagged'],
            'tickets_without_due_date' => (int)$flight['no_due'],
            'tickets_by_state' => $byState,
        );

        return array(
            'generated_at' => $now,
            'version' => defined('MAJOR_VERSION') ? MAJOR_VERSION : '',
            'metrics' => $metrics,
            'opened_per_day' => $this->openedPerDay($days),
            'tickets' => $this->ticketList($list, $limit),
        );
    }

    /**
     * Number of tickets created per day for the last $days days, with
     * empty days filled in so that Grafana can plot a continuous series.
     */
    protected function openedPerDay($days) {
        $series = array();
        $today = $this->scalar('SELECT CURDATE() AS today');
        if (!$today)
            $today = date('Y-m-d');

        $res = $this->query(
            'SELECT DATE(t.created) AS day, COUNT(*) AS cnt'
            .' FROM '.TICKET_TABLE.' t'
            .' WHERE t.created >= (CURDATE() - INTERVAL '.((int)$days - 1).' DAY)'
            .' GROUP BY DATE(t.created)'
            .' ORDER BY day ASC');
        while ($row = db_fetch_array($res))
            $series[$row['day']] = (int)$row['cnt'];

        $out = array();
        $start = strtotime($today) - (($days - 1) * 86400);
        for ($i = 0; $i < $days; $i++) {
            $day = date('Y-m-d', $start + ($i * 86400));
            $out[] = array(
                'date' => $day,
                'count' => isset($series[$day]) ? $series[$day] : 0,
            );
        }
        return $out;
    }

    /**
     * Tickets currently being worked on (status state `open`), or every
     * unresolved ticket when $list is `all_open`.
     */
    protected function ticketList($list, $limit) {
        if ($list === 'none' || $limit < 1)
            return array();

        if (class_exists('TicketForm')
                && method_exists('TicketForm', 'ensureDynamicDataView'))
            TicketForm::ensureDynamicDataView(true, false);

        $where = ($list === 'all_open')
            ? "s.state NOT IN ('closed', 'resolved')"
            : "s.state = 'open'";

        $res = $this->query(
            'SELECT t.ticket_id, t.number, t.created, t.updated,'
            .' t.duedate, t.est_duedate, t.isoverdue, t.staff_id, t.team_id,'
            .' t.dept_id, t.isanswered,'
            .' s.name AS status_name, s.state AS status_state,'
            .' COALESCE(p.priority_desc, p.priority, c.priority) AS priority_name,'
            .' c.subject AS cdata_subject,'
            .' st.firstname AS staff_firstname, st.lastname AS staff_lastname,'
            .' tm.name AS team_name, d.name AS dept_name'
            .' FROM '.TICKET_TABLE.' t'
            .' JOIN '.TICKET_STATUS_TABLE.' s ON s.id = t.status_id'
            .' LEFT JOIN '.TICKET_CDATA_TABLE.' c ON c.ticket_id = t.ticket_id'
            .' LEFT JOIN '.TICKET_PRIORITY_TABLE.' p ON CAST(p.priority_id AS CHAR) = c.priority'
            .' LEFT JOIN '.STAFF_TABLE.' st ON st.staff_id = t.staff_id'
            .' LEFT JOIN '.TEAM_TABLE.' tm ON tm.team_id = t.team_id'
            .' LEFT JOIN '.DEPT_TABLE.' d ON d.id = t.dept_id'
            ." WHERE $where"
            .' ORDER BY t.isoverdue DESC,'
            .' COALESCE(t.duedate, t.est_duedate) IS NULL,'
            .' COALESCE(t.duedate, t.est_duedate) ASC,'
            .' t.created ASC'
            .' LIMIT '.(int)$limit);

        $tickets = array();
        $ids = array();
        while ($row = db_fetch_array($res)) {
            $tickets[] = $row;
            $ids[] = (int)$row['ticket_id'];
        }
        if (!$tickets)
            return array();

        $subjects = $this->subjects($ids);
        global $cfg;
        $base = ($cfg && method_exists($cfg, 'getBaseUrl'))
            ? rtrim($cfg->getBaseUrl(), '/') : '';

        $out = array();
        foreach ($tickets as $t) {
            $due = $t['duedate'] ?: $t['est_duedate'];
            $assignee = trim($t['staff_firstname'].' '.$t['staff_lastname']);
            if ($assignee === '' && $t['team_name'])
                $assignee = $t['team_name'];

            $out[] = array(
                'number' => $t['number'],
                'subject' => (isset($subjects[$t['ticket_id']]) && $subjects[$t['ticket_id']] !== '')
                    ? $subjects[$t['ticket_id']]
                    : (string)($t['cdata_subject'] ?? ''),
                'status' => $t['status_name'],
                'state' => $t['status_state'],
                'priority' => $t['priority_name'],
                'assignee' => $assignee !== '' ? $assignee : null,
                'assigned' => (bool)($t['staff_id'] || $t['team_id']),
                'department' => $t['dept_name'],
                'overdue' => (bool)$t['isoverdue'],
                'unanswered' => !$t['isanswered'],
                'due_date' => $due ?: null,
                'created' => $t['created'],
                'updated' => $t['updated'],
                'url' => $base ? $base.'/scp/tickets.php?id='.$t['ticket_id'] : null,
            );
        }
        return $out;
    }

    /**
     * Fetch the ticket subject for a set of ticket ids in one query.
     * The subject lives on the ticket dynamic form.
     */
    protected function subjects(array $ids) {
        $subjects = array();
        if (!$ids)
            return $subjects;

        $idList = implode(',', array_map('intval', $ids));
        $sql = 'SELECT entry.object_id AS tid, ans.value AS subject'
            .' FROM '.FORM_ENTRY_TABLE.' entry'
            .' JOIN '.FORM_ANSWER_TABLE.' ans ON ans.entry_id = entry.id'
            .' JOIN '.FORM_FIELD_TABLE.' field ON field.id = ans.field_id'
            ." WHERE entry.object_type = '".ObjectModel::OBJECT_TYPE_TICKET."'"
            ." AND field.name = 'subject'"
            .' AND entry.object_id IN ('.$idList.')';

        if (($form = TicketForm::getInstance())
                && method_exists($form, 'getFormId')
                && ($formId = (int)$form->getFormId()) > 0)
            $sql .= ' AND entry.form_id = '.$formId;

        if (($res = @db_query($sql, false)))
            while ($row = db_fetch_array($res))
                $subjects[(int)$row['tid']] = (string)$row['subject'];

        return $subjects;
    }

    /**
     * Render the collected metrics in the Prometheus text exposition
     * format (version 0.0.4).
     */
    protected function toPrometheus(array $data) {
        $m = $data['metrics'];
        $out = '';

        $out .= $this->help('osticket_info',
            'osTicket build information', 'gauge');
        $out .= $this->sample('osticket_info', 1, array(
            'version' => $data['version'],
        ));

        $out .= $this->help('osticket_tickets',
            'Number of tickets grouped by status state', 'gauge');
        foreach ($m['tickets_by_state'] as $state => $count)
            $out .= $this->sample('osticket_tickets', $count,
                array('state' => $state));

        $out .= $this->help('osticket_tickets_created_total',
            'Total number of tickets ever created', 'counter');
        $out .= $this->sample('osticket_tickets_created_total',
            $m['tickets_opened_total']);

        $out .= $this->help('osticket_tickets_opened',
            'Number of tickets created within a rolling window', 'gauge');
        $out .= $this->sample('osticket_tickets_opened',
            $m['tickets_opened_today'], array('window' => 'today'));
        $out .= $this->sample('osticket_tickets_opened',
            $m['tickets_opened_24h'], array('window' => '24h'));
        $out .= $this->sample('osticket_tickets_opened',
            $m['tickets_opened_7d'], array('window' => '7d'));

        $gauge = array(
            'osticket_tickets_active' => array(
                'Tickets which are neither resolved nor closed', $m['tickets_active']),
            'osticket_tickets_in_progress' => array(
                'Tickets in the active work queue (status state "open")',
                $m['tickets_in_progress']),
            'osticket_tickets_unassigned' => array(
                'Active tickets not assigned to an agent or a team',
                $m['tickets_unassigned']),
            'osticket_tickets_due_in_7_days' => array(
                'Active tickets due within the next 7 days',
                $m['tickets_due_in_7_days']),
            'osticket_tickets_overdue' => array(
                'Active tickets whose due date has already passed',
                $m['tickets_overdue']),
            'osticket_tickets_overdue_flagged' => array(
                'Active tickets flagged as overdue by osTicket',
                $m['tickets_overdue_flagged']),
            'osticket_tickets_without_due_date' => array(
                'Active tickets without a due date',
                $m['tickets_without_due_date']),
            'osticket_tickets_resolved' => array(
                'Tickets in a resolved status', $m['tickets_resolved']),
            'osticket_tickets_closed' => array(
                'Tickets in a closed status', $m['tickets_closed']),
        );
        foreach ($gauge as $name => $spec)
            $out .= $this->help($name, $spec[0], 'gauge')
                . $this->sample($name, $spec[1]);

        $out .= $this->help('osticket_scrape_timestamp_seconds',
            'Unix time the metrics were collected at', 'gauge');
        $out .= $this->sample('osticket_scrape_timestamp_seconds',
            strtotime($data['generated_at']) ?: time());

        return $out;
    }

    protected function help($name, $help, $type) {
        return "# HELP $name $help\n# TYPE $name $type\n";
    }

    protected function sample($name, $value, $labels = array()) {
        $suffix = '';
        if ($labels) {
            $parts = array();
            foreach ($labels as $k => $v)
                $parts[] = $k.'="'.addcslashes((string)$v, "\\\"\n").'"';
            $suffix = '{'.implode(',', $parts).'}';
        }
        return $name.$suffix.' '.(0 + $value)."\n";
    }

    protected function query($sql) {
        if (!($res = db_query($sql)))
            $this->exerr(500, __('Unable to collect metrics'));
        return $res;
    }

    protected function row($sql) {
        $res = $this->query($sql);
        $row = db_fetch_array($res);
        return is_array($row) ? $row : array();
    }

    protected function scalar($sql) {
        $row = $this->row($sql);
        if (!$row)
            return null;
        $values = array_values($row);
        return count($values) ? $values[0] : null;
    }
}
