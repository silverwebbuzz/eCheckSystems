@extends('layouts/layoutMaster')

@section('title', 'Send Email to Clients')

<!-- Vendor Styles -->
@section('vendor-style')
    @vite([
        'resources/assets/vendor/libs/select2/select2.scss',
        'resources/assets/vendor/libs/quill/editor.scss',
        'resources/assets/vendor/libs/quill/typography.scss',
        'resources/assets/vendor/libs/quill/katex.scss'
    ])
@endsection

<!-- Vendor Scripts -->
@section('vendor-script')
    @vite([
        'resources/assets/vendor/libs/select2/select2.js',
        'resources/assets/vendor/libs/quill/katex.js',
        'resources/assets/vendor/libs/quill/quill.js'
    ])
@endsection

<!-- Page Scripts -->
@section('page-script')
    @vite([
        'resources/assets/js/form-layouts.js',
        'resources/assets/js/forms-editors.js'
    ])

    <script>
        window.addEventListener('load', function () {
            const CLIENTS = @json($clients);
            const BATCH_SIZE = @json($batchSize);
            const SEND_URL = @json(route('admin.bulk-email.send'));
            const CSRF = @json(csrf_token());
            const GROUP_LABELS = { trial: 'Trial', paid: 'Paid', no_plan: 'No plan yet', pending: 'Pending approval' };
            const STATUS = {
                sent: ['Accepted', 'bg-label-success'],
                failed: ['Failed', 'bg-label-danger'],
                skipped: ['Skipped', 'bg-label-secondary'],
                unknown: ['Not sure', 'bg-label-warning'],
                no_reply: ['No reply', 'bg-label-warning'],
                waiting: ['Not tried', 'bg-label-secondary'],
            };
            // Only these are tried again. The server never emails the same address twice for one send.
            const RETRY = ['failed', 'no_reply', 'waiting'];

            const el = id => document.getElementById(id);
            const quill = new Quill('#editor', {
                theme: 'snow',
                placeholder: 'Type something...',
                modules: {
                    toolbar: [
                        ['bold', 'italic', 'underline', 'strike'],
                        [{ 'header': 1 }, { 'header': 2 }, 'blockquote', 'code-block'],
                        [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                        ['link', 'image', 'video'],
                        ['clean']
                    ]
                }
            });

            let job = null; // the email being confirmed or sent
            let sending = false;

            function inGroup(group) {
                if (group === 'approved') return CLIENTS.filter(c => c.group !== 'pending');
                return CLIENTS.filter(c => c.group === group);
            }

            // Show how many clients are in each group
            Array.from(el('group').options).forEach(function (option) {
                if (option.value && option.value !== 'manual') {
                    option.textContent += ' (' + inGroup(option.value).length + ')';
                }
            });

            el('group').addEventListener('change', function () {
                el('manual-box').classList.toggle('d-none', this.value !== 'manual');
            });

            function chosenClients() {
                if (el('group').value !== 'manual') return inGroup(el('group').value);
                const ids = Array.from(el('clients').selectedOptions).map(o => Number(o.value));
                return CLIENTS.filter(c => ids.includes(c.id));
            }

            function showMessage(type, text) {
                el('message').className = 'alert alert-' + type;
                el('message').textContent = text;
            }

            function cell(row, text) {
                const td = row.insertCell();
                td.textContent = text;
                return td;
            }

            // ----- Step 1: check the form and show who will receive the email -----
            el('review-btn').addEventListener('click', function () {
                const recipients = chosenClients();
                const subject = el('subject').value.trim();
                const hasBody = quill.getText().trim() !== '' || quill.root.querySelector('img, iframe');

                if (!el('group').value) return showMessage('danger', 'Please choose who should receive this email.');
                if (!recipients.length) return showMessage('danger', 'There are no clients to send to. Please choose at least one.');
                if (!subject) return showMessage('danger', 'Subject is required.');
                if (!hasBody) return showMessage('danger', 'Body is required.');
                if (quill.root.querySelector('iframe')) {
                    return showMessage('danger', 'Embedded videos do not show in emails. Please remove the video and add a link to it instead.');
                }

                job = {
                    // One ID per email, so a retry never emails the same address twice
                    sendId: ([1e7] + -1e3 + -4e3 + -8e3 + -1e11).replace(/[018]/g, c =>
                        (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16)),
                    subject: subject,
                    body: quill.root.innerHTML,
                    recipients: recipients,
                    results: {},
                };

                el('message').className = 'd-none';
                el('confirm-subject').textContent = subject;
                el('confirm-count').textContent = recipients.length;
                el('send-btn').textContent = 'Send to ' + recipients.length + (recipients.length === 1 ? ' client' : ' clients');
                el('confirm-rows').replaceChildren();
                recipients.forEach(function (c) {
                    const row = el('confirm-rows').insertRow();
                    cell(row, c.name);
                    cell(row, c.email);
                    cell(row, GROUP_LABELS[c.group]);
                });
                el('compose').classList.add('d-none');
                el('confirm').classList.remove('d-none');
            });

            el('back-btn').addEventListener('click', function () {
                job = null;
                el('confirm').classList.add('d-none');
                el('compose').classList.remove('d-none');
            });

            // ----- Step 2: send a few at a time and show the result for each client -----
            function render() {
                const counts = {};
                el('result-rows').replaceChildren();
                job.recipients.forEach(function (c) {
                    const result = job.results[c.id] || { status: 'waiting', message: '' };
                    counts[result.status] = (counts[result.status] || 0) + 1;
                    const row = el('result-rows').insertRow();
                    cell(row, c.name);
                    cell(row, c.email);
                    const badge = document.createElement('span');
                    badge.className = 'badge ' + STATUS[result.status][1];
                    badge.textContent = STATUS[result.status][0];
                    cell(row, '').appendChild(badge);
                    cell(row, result.message);
                });
                el('totals').textContent = Object.keys(STATUS).filter(k => counts[k])
                    .map(k => STATUS[k][0] + ': ' + counts[k]).join('  |  ');
                return counts;
            }

            async function sendBatch(batch) {
                const response = await fetch(SEND_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': CSRF,
                    },
                    body: JSON.stringify({
                        send_id: job.sendId,
                        clients: batch.map(c => c.id),
                        subject: job.subject,
                        body: job.body,
                    }),
                });
                // These are refused before any email is sent
                const refused = {
                    401: 'Your login has expired.',
                    413: 'The email is too large. Please use smaller images.',
                    419: 'Your login has expired.',
                    422: 'The email was not accepted. Please check the subject and body.',
                };
                if (refused[response.status]) return { refused: refused[response.status] };
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const data = await response.json();
                if (!Array.isArray(data.results)) throw new Error('Unexpected reply');
                return data;
            }

            async function run() {
                if (sending) return; // ignore double clicks
                sending = true;
                let stopped = '';
                el('confirm').classList.add('d-none');
                el('results').classList.remove('d-none');
                el('retry-btn').classList.add('d-none');
                el('new-btn').classList.add('d-none');
                showMessage('info', 'Sending. Please keep this page open.');

                const todo = job.recipients.filter(c => RETRY.includes((job.results[c.id] || { status: 'waiting' }).status));
                render();

                for (let i = 0; i < todo.length && !stopped; i += BATCH_SIZE) {
                    const batch = todo.slice(i, i + BATCH_SIZE);
                    try {
                        const data = await sendBatch(batch);
                        if (data.refused) {
                            stopped = data.refused;
                        } else {
                            data.results.forEach(r => { job.results[r.id] = r; });
                        }
                    } catch (e) {
                        stopped = 'The server did not reply.';
                        batch.forEach(function (c) {
                            job.results[c.id] = { status: 'no_reply', message: 'May have been sent. Retry is safe: it will not be sent twice.' };
                        });
                    }
                    render();
                }

                const counts = render();
                const accepted = counts.sent || 0;
                sending = false;
                el('retry-btn').classList.toggle('d-none', !RETRY.some(k => counts[k]));
                el('new-btn').classList.remove('d-none');

                if (stopped) {
                    showMessage('danger', 'Sending stopped: ' + stopped + ' Please save this list before you leave or refresh the page, '
                        + 'so no one is emailed twice. If you start again, only choose clients marked Not tried or Failed.');
                } else if (accepted === job.recipients.length) {
                    showMessage('success', 'All ' + accepted + ' emails were accepted for sending.');
                } else {
                    showMessage('warning', accepted + ' of ' + job.recipients.length + ' emails were accepted for sending. Please check the list below.');
                }
            }

            el('send-btn').addEventListener('click', run);
            el('retry-btn').addEventListener('click', run);
            el('new-btn').addEventListener('click', function () { window.location.reload(); });

            window.addEventListener('beforeunload', function (e) {
                if (sending) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });
        });
    </script>

@endsection

@section('content')
    @if ($mailDisabled)
        <div class="alert alert-warning">This site is not set up to send real emails. Nothing will be delivered.</div>
    @endif

    <div id="message" class="{{ $errors->any() ? 'alert alert-danger' : 'd-none' }}" role="alert">
        @if ($errors->any())
            This page has been updated. Nothing was sent. Please enter your email again.
        @endif
    </div>

    {{-- 1. Write the email --}}
    <div id="compose" class="card mb-6">
        <div class="card-header d-flex align-items-center justify-content-between">
            <h5 class="mb-0">Send Email To Clients</h5>
            <button type="button" id="review-btn" class="btn btn-primary">Review recipients</button>
        </div>

        <div class="card-body">
            <div class="mb-4">
                <label class="form-label" for="group">Who should receive this email?</label>
                <select id="group" class="form-select" autocomplete="off">
                    <option value="">Please choose</option>
                    <option value="approved">All approved active clients</option>
                    <option value="trial">Trial clients</option>
                    <option value="paid">Paid clients</option>
                    <option value="pending">Pending approval</option>
                    <option value="manual">Choose clients by name</option>
                </select>
                <small class="text-muted">Inactive clients and clients marked as fraud are never included.</small>
            </div>

            <div id="manual-box" class="mb-4 d-none">
                <label class="form-label" for="clients">Clients</label>
                <select id="clients" class="form-select select2" style="width: 100%" multiple autocomplete="off">
                    @foreach ($clients as $client)
                        <option value="{{ $client['id'] }}">{{ $client['name'] }} ({{ $client['email'] }}){{ $client['group'] === 'pending' ? ' - Pending approval' : '' }}</option>
                    @endforeach
                </select>
            </div>

            <div class="mb-4">
                <label class="form-label" for="subject">Subject</label>
                <input type="text" id="subject" class="form-control" maxlength="255">
            </div>

            <div class="mb-4">
                <label class="form-label">Body</label>
                <div id="editor" style="height: 300px;"></div>
            </div>
        </div>
    </div>

    {{-- 2. Confirm who will receive it --}}
    <div id="confirm" class="card mb-6 d-none">
        <div class="card-header">
            <h5 class="mb-1">Please check before sending</h5>
            <div>Subject: <strong id="confirm-subject"></strong></div>
            <div>Recipients: <strong id="confirm-count"></strong></div>
        </div>
        <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
            <table class="table">
                <thead><tr><th>Name</th><th>Email</th><th>Type</th></tr></thead>
                <tbody id="confirm-rows"></tbody>
            </table>
        </div>
        <div class="card-body">
            <button type="button" id="send-btn" class="btn btn-primary me-2">Send</button>
            <button type="button" id="back-btn" class="btn btn-label-secondary">Back</button>
        </div>
    </div>

    {{-- 3. Result for each client --}}
    <div id="results" class="card mb-6 d-none">
        <div class="card-header">
            <h5 class="mb-1">Results</h5>
            <div id="totals" class="fw-bold"></div>
            <small class="text-muted">"Accepted" means the email service took the email. It does not guarantee it reached the inbox.</small>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Name</th><th>Email</th><th>Result</th><th>Details</th></tr></thead>
                <tbody id="result-rows"></tbody>
            </table>
        </div>
        <div class="card-body">
            <button type="button" id="retry-btn" class="btn btn-primary me-2 d-none">Retry unsent</button>
            <button type="button" id="new-btn" class="btn btn-label-secondary d-none">Write a new email</button>
        </div>
    </div>
@endsection
