<?php

include_once INCLUDE_DIR.'class.api.php';
include_once INCLUDE_DIR.'class.ticket.php';

class TicketApiController extends ApiController {

    # Supported arguments -- anything else is an error. These items will be
    # inspected _after_ the fixup() method of the ApiXxxDataParser classes
    # so that all supported input formats should be supported
    function getRequestStructure($format, $data=null) {
        $supported = array(
            "alert", "autorespond", "source", "topicId",
            "attachments" => array("*" =>
                array("name", "type", "data", "encoding", "size")
            ),
            "message", "ip", "priorityId",
            "system_emails" => array(
                "*" => "*"
            ),
            "thread_entry_recipients" => array (
                "*" => array("to", "cc")
            )
        );
        # Fetch dynamic form field names for the given help topic and add
        # the names to the supported request structure
        if (isset($data['topicId'])
                && ($topic = Topic::lookup($data['topicId']))
                && ($forms = $topic->getForms())) {
            foreach ($forms as $form)
                foreach ($form->getDynamicFields() as $field)
                    $supported[] = $field->get('name');
        }

        # Ticket form fields
        # TODO: Support userId for existing user
        if(($form = TicketForm::getInstance()))
            foreach ($form->getFields() as $field)
                $supported[] = $field->get('name');

        # User form fields
        if(($form = UserForm::getInstance()))
            foreach ($form->getFields() as $field)
                $supported[] = $field->get('name');

        switch ($format) {
            case 'email':
                $supported = array_merge($supported, [
                    'header', 'mid', 'emailId', 'to-email-id', 'ticketId', 'reply-to',
                    'reply-to-name', 'in-reply-to', 'references', 'thread-type', 'system_emails',
                    'mailflags' => ['bounce', 'auto-reply', 'spam', 'viral'],
                    'recipients' => ['*' => ['name', 'email', 'source']]
                ]);
                $supported['attachments']['*'][] = 'cid';
                break;
            case 'json':
            case 'xml':
                $supported = array_merge($supported, [
                    'duedate', 'slaId', 'staffId',
                    'note', 'status_id', 'title',
                    'note_status_id', 'reply_status_id',
                    'tids', 'childStatusId', 'parentStatusId', 'combine', 'delete-child', 'move-tasks', 'participants',
                    'merge_type', 'child_status_id', 'parent_status_id', 'delete_child', 'move_tasks',
                ]);
                break;
        }

        return $supported;
    }

    /*
     Validate data - overwrites parent's validator for additional validations.
    */
    function validate(&$data, $format, $strict=true) {
        global $ost;

        //Call parent to Validate the structure
        if(!parent::validate($data, $format, $strict) && $strict)
            $this->exerr(400, __('Unexpected or invalid data received'));

        // Use the settings on the thread entry on the ticket details
        // form to validate the attachments in the email
        $tform = TicketForm::objects()->one()->getForm();
        $messageField = $tform->getField('message');
        $fileField = $messageField->getWidget()->getAttachments();

        // Nuke attachments IF API files are not allowed.
        if (!$messageField->isAttachmentsEnabled())
            $data['attachments'] = array();

        //Validate attachments: Do error checking... soft fail - set the error and pass on the request.
        if (isset($data['attachments']) && is_array($data['attachments'])) {
            foreach($data['attachments'] as &$file) {
                // API clients supply content, not internal storage metadata or
                // callbacks. Preserve server-created email attachment callbacks.
                if (in_array(strtolower($format), array('xml', 'json')))
                    $file = array_intersect_key($file, array_flip(array(
                        'name', 'type', 'data', 'encoding'
                    )));

                if ($file['encoding'] && !strcasecmp($file['encoding'], 'base64')) {
                    if(!($file['data'] = base64_decode($file['data'], true)))
                        $file['error'] = sprintf(__('%s: Poorly encoded base64 data'),
                            Format::htmlchars($file['name']));
                }
                // Validate and save immediately
                try {
                    $F = $fileField->uploadAttachment($file);
                    $file['id'] = $F->getId();
                }
                catch (FileUploadError $ex) {
                    $name = $file['name'];
                    $file = array();
                    $file['error'] = Format::htmlchars($name) . ': ' . $ex->getMessage();
                }
            }
            unset($file);
        }

        return true;
    }


    function create($format) {

        if (!($key=$this->requireApiKey()) || !$key->canCreateTickets())
            return $this->exerr(401, __('API key not authorized'));

        $ticket = null;
        if (!strcasecmp($format, 'email')) {
            // Process remotely piped emails - could be a reply...etc.
            $ticket = $this->processEmailRequest();
        } else {
            // Get and Parse request body data for the format
            $ticket = $this->createTicket($this->getRequest($format));
        }



        if ($ticket)
            $this->response(201, $ticket->getNumber());
        else
            $this->exerr(500, _S("unknown error"));

    }

    function listTickets() {

        if (!($key = $this->requireApiKey()) || !$key->canReadTickets())
            return $this->exerr(401, __('API key not authorized'));

        $tickets = Ticket::objects()
            ->exclude(array(
                'status__state' => 'closed',
            ))
            ->order_by('-created');

        $results = array();
        foreach ($tickets as $t) {
            $status = $t->getStatus();
            $results[] = array(
                'number' => $t->getNumber(),
                'subject' => $t->getSubject(),
                'due_date' => $t->getDueDate(),
                'status' => $status ? $status->getName() : '',
            );
        }

        $data = array('tickets' => $results, 'count' => count($results));
        Http::response(200, json_encode($data, JSON_PRETTY_PRINT), 'application/json');
        exit();
    }

    function read($id, $format) {

        if (!($key = $this->requireApiKey()) || !$key->canReadTickets())
            return $this->exerr(401, __('API key not authorized'));

        if (!($ticket = Ticket::lookupByNumber($id)))
            return $this->exerr(404, __('Ticket not found'));

        if ($ticket->isClosed())
            return $this->exerr(403, __('Ticket is closed'));

        $status = $ticket->getStatus();
        $original = null;
        if ($ticket->getThread()) {
            $entry = $ticket->getThread()->entries->filter(array(
                'type' => MessageThreadEntry::ENTRY_TYPE,
                'flags__hasbit' => ThreadEntry::FLAG_ORIGINAL_MESSAGE,
            ))->order_by('id')->first();
            if ($entry) {
                $original = array(
                    'body' => (string) $entry->getBody(),
                    'date' => $entry->getCreateDate(),
                    'poster' => $entry->getPoster(),
                );
            }
        }

        $data = array(
            'number' => $ticket->getNumber(),
            'subject' => $ticket->getSubject(),
            'status' => array(
                'id' => $status ? $status->getId() : null,
                'name' => $status ? $status->getName() : null,
                'state' => $ticket->getState(),
            ),
            'created' => $ticket->getCreateDate(),
            'original_message' => $original,
        );

        if ($format === 'json') {
            Http::response(200, json_encode($data, JSON_PRETTY_PRINT), 'application/json');
        } elseif ($format === 'xml') {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<ticket>\n";
            $xml .= $this->arrayToXml($data, 1);
            $xml .= '</ticket>';
            Http::response(200, $xml, 'text/xml');
        }
        exit();
    }

    function update($id, $format) {

        if (!($key = $this->requireApiKey()) || !$key->canUpdateTickets())
            return $this->exerr(401, __('API key not authorized'));

        if (!($ticket = Ticket::lookupByNumber($id)))
            return $this->exerr(404, __('Ticket not found'));

        global $thisstaff;
        $thisstaff = $key->getStaff();
        if (!$thisstaff)
            return $this->exerr(401,
                __('API key must be associated with a staff member to update tickets'));

        $data = $this->getRequest($format, false);

        $errors = array();
        if ($ticket->update($data, $errors)) {
            if (isset($data['status_id'])
                && ($status = TicketStatus::lookup($data['status_id']))
            ) {
                $status_errors = array();
                $ticket->setStatus($status, '', $status_errors);
            }
            $this->response(200, $ticket->getNumber());
        } else {
            $this->exerr(400, Format::array_implode("\n", "\n", $errors));
        }
    }

    function postReply($id, $format) {

        if (!($key = $this->requireApiKey()) || !$key->canUpdateTickets())
            return $this->exerr(401, __('API key not authorized'));

        if (!($ticket = Ticket::lookupByNumber($id)))
            return $this->exerr(404, __('Ticket not found'));

        global $thisstaff;
        $thisstaff = $key->getStaff();
        if (!$thisstaff)
            return $this->exerr(401,
                __('API key must be associated with a staff member to post replies'));

        $data = $this->getRequest($format);

        if (!isset($data['message']) || !$data['message'])
            return $this->exerr(400, __('Message content is required'));

        $data['response'] = $data['message'];

        $errors = array();
        $alert = isset($data['alert']) ? (bool) $data['alert'] : true;
        if ($ticket->postReply($data, $errors, $alert))
            $this->response(201, $ticket->getNumber());
        else
            $this->exerr(400, Format::array_implode("\n", "\n", $errors));
    }

    function postNote($id, $format) {

        if (!($key = $this->requireApiKey()) || !$key->canUpdateTickets())
            return $this->exerr(401, __('API key not authorized'));

        if (!($ticket = Ticket::lookupByNumber($id)))
            return $this->exerr(404, __('Ticket not found'));

        global $thisstaff;
        $thisstaff = $key->getStaff();
        if (!$thisstaff)
            return $this->exerr(401,
                __('API key must be associated with a staff member to post internal notes'));

        $data = $this->getRequest($format);

        if (!isset($data['note']) || !$data['note'])
            return $this->exerr(400, __('Note content is required'));

        $errors = array();
        if ($ticket->postNote($data, $errors, $thisstaff))
            $this->response(201, $ticket->getNumber());
        else
            $this->exerr(400, Format::array_implode("\n", "\n", $errors));
    }

    function postMerge($id, $format) {

        if (!($key = $this->requireApiKey()) || !$key->canUpdateTickets())
            return $this->exerr(401, __('API key not authorized'));

        if (!($ticket = Ticket::lookupByNumber($id)))
            return $this->exerr(404, __('Ticket not found'));

        global $thisstaff;
        $thisstaff = $key->getStaff();
        if (!$thisstaff)
            return $this->exerr(401,
                __('API key must be associated with a staff member to merge tickets'));

        $data = $this->getRequest($format);

        if (!isset($data['tids']) || !is_array($data['tids']) || empty($data['tids']))
            return $this->exerr(400, __('At least one ticket ID is required for merge'));

        // The parent ticket is the one being merged INTO (the target)
        // The tids are the child tickets to merge
        $childTickets = array();
        foreach ($data['tids'] as $tid) {
            if ($child = Ticket::lookupByNumber($tid)) {
                if ($child->getId() == $ticket->getId())
                    continue; // skip self
                $childTickets[] = $child;
            }
        }

        if (empty($childTickets))
            return $this->exerr(400, __('No valid tickets to merge'));

        // Prepare merge options
        $options = array(
            'tids' => array_map(function($t) { return $t->getId(); }, $childTickets),
            'parentId' => $ticket->getId(),
            'mergeType' => $data['merge_type'] ?? 'combine',
            'combine' => ($data['merge_type'] ?? 'combine') === 'combine',
            'childStatusId' => $data['child_status_id'] ?? 3, // closed by default
            'parentStatusId' => $data['parent_status_id'] ?? 0,
            'participants' => $data['participants'] ?? 'all',
            'delete-child' => isset($data['delete_child']) ? (bool)$data['delete_child'] : false,
            'move-tasks' => isset($data['move_tasks']) ? (bool)$data['move_tasks'] : true,
        );

        // Call the merge function
        $result = Ticket::merge($options);

        if ($result === false) {
            return $this->exerr(400, __('Unable to merge tickets'));
        }

        $this->response(200, $ticket->getNumber());
    }

    /* private helper functions */

    function createTicket($data, $source = 'API') {

        # Pull off some meta-data
        $alert       = (bool) (isset($data['alert'])       ? $data['alert']       : true);
        $autorespond = (bool) (isset($data['autorespond']) ? $data['autorespond'] : true);

        // Assign default value to source if not defined, or defined as NULL
        $data['source'] ??= $source;

        // An API key can create a ticket, but cannot authorize posting a
        // staff canned reply or reuse an existing server-side file ID.
        if (!strcasecmp($source, 'API'))
            unset($data['cannedResponseId'], $data['files']);

        // Create the ticket with the data (attempt to anyway)
        $errors = array();
        if (($ticket = Ticket::create($data, $errors, $data['source'],
                        $autorespond, $alert)) &&  !$errors)
            return $ticket;

        // Ticket create failed Bigly - got errors?
        $title = null;
        // Got errors?
        if (count($errors)) {
            // Ticket denied? Say so loudly so it can standout from generic
            // validation errors
            if (isset($errors['errno']) && $errors['errno'] == 403) {
                $title = _S('Ticket denied');
                $error = sprintf("%s: %s\n\n%s",
                        $title, $data['email'], $errors['err']);
            } else {
                // unpack the errors
                $error = Format::array_implode("\n", "\n", $errors);
            }
        } else {
            // unknown reason - default
            $error = _S('unknown error');
        }

        $error = sprintf('%s :%s',
                _S('Unable to create new ticket'), $error);
        return $this->exerr($errors['errno'] ?: 500, $error, $title);
    }

    function processEmailRequest() {
        return $this->processEmail();
    }

    function processEmail($data=false, array $defaults = []) {

        try {
            if (!$data)
                $data = $this->getEmailRequest();
            elseif (!is_array($data))
                $data = $this->parseEmail($data);
        } catch (Exception $ex)  {
            throw new EmailParseError($ex->getMessage());
        }

        $data = array_merge($defaults, $data);
        // A matched reply returns before ticket-creation filters run. Apply
        // the sender banlist here so it covers both replies and new tickets.
        if (!empty($data['email']) && Banlist::isBanned($data['email'])) {
            $error = sprintf(_S('Email from banned address denied: %s'),
                $data['email']);
            if (!empty($data['mid'])) {
                $entry = new ThreadEntry();
                $entry->logEmailHeaders(0, $data['mid']);
            }
            if ($this->isCli()) {
                $this->onError(403, $error, _S('Ticket denied'), true);
                throw new TicketDenied($error);
            }
            return $this->exerr(403, $error);
        }

        $seen = false;
        if (($entry = ThreadEntry::lookupByEmailHeaders($data, $seen))
            && ($message = $entry->postEmail($data))
        ) {
            if ($message instanceof ThreadEntry) {
                return $message->getThread()->getObject();
            }
            else if ($seen) {
                // Email has been processed previously
                return $entry->getThread()->getObject();
            }
        }

        // Allow continuation of thread without initial message or note
        elseif (($thread = Thread::lookupByEmailHeaders($data))
            && ($message = $thread->postEmail($data))
        ) {
            return $thread->getObject();
        }

        // All emails which do not appear to be part of an existing thread
        // will always create new "Tickets". All other objects will need to
        // be created via the web interface or the API
        try {
            return $this->createTicket($data, 'Email');
        } catch (TicketApiError $err) {
            // Check if the ticket was denied by a filter or banlist
            if ($err->isDenied() && $data['mid']) {
                // We need to log the Message-Id (mid) so we don't
                // process the same email again in subsequent fetches
                $entry = new ThreadEntry();
                $entry->logEmailHeaders(0, $data['mid']);
                // throw TicketDenied exception so the caller can handle it
                // accordingly
                throw new TicketDenied($err->getMessage());
            } else {
                // otherwise rethrow this bad baby as it is!
                throw $err;
            }
        }
    }

    private function arrayToXml($data, $depth=0) {
        $xml = '';
        $indent = str_repeat('  ', $depth + 1);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $xml .= $indent . "<{$key}>\n";
                $xml .= $this->arrayToXml($value, $depth + 1);
                $xml .= $indent . "</{$key}>\n";
            } else {
                $escaped = htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8');
                $xml .= $indent . "<{$key}>{$escaped}</{$key}>\n";
            }
        }
        return $xml;
    }
}

//Local email piping controller - no API key required!
class PipeApiController extends TicketApiController {

    // Overwrite grandparent's (ApiController) response method.
    function response($code, $resp) {

        // It's important to use postfix exit codes for local piping instead
        // of HTTP's so the piping script can process them accordingly
        switch($code) {
            case 201: //Success
                $exitcode = 0;
                break;
            case 400:
                $exitcode = 66;
                break;
            case 401: /* permission denied */
            case 403:
                $exitcode = 77;
                break;
            case 415:
            case 416:
            case 417:
            case 501:
                $exitcode = 65;
                break;
            case 503:
                $exitcode = 69;
                break;
            case 500: //Server error.
            default: //Temp (unknown) failure - retry
                $exitcode = 75;
        }
        //We're simply exiting - MTA will take care of the rest based on exit code!
        exit($exitcode);
    }

    static function process($sapi=null) {
        $pipe = new PipeApiController($sapi);
        if (($ticket=$pipe->processEmail()))
           return $pipe->response(201,
                   is_object($ticket) ? $ticket->getNumber() : $ticket);

        return $pipe->exerr(416, __('Request failed - retry again!'));
    }

    static function local() {
        return self::process('cli');
    }
}

class TicketApiError extends Exception {

    // Check if exception is because of denial
    public function isDenied() {
        return ($this->getCode() === 403);
    }
}

class TicketDenied extends Exception {}
class EmailParseError extends Exception {}

?>
