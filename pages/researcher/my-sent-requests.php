<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/core/auth.php';

requireRole('academic');

$user = currentUser();
$pdo = getConnection();

$researcherId = (int) $user['user_id'];

function escapeSentRequest($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$invitationError = '';
$invitationSuccess = (string)($_SESSION['sent_invitation_success'] ?? '');
unset($_SESSION['sent_invitation_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? null;

    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        $invitationError = 'Invalid request token. Refresh the page and try again.';
    } elseif (!is_int($requestId) || $requestId < 1 || $action !== 'cancel_pending') {
        http_response_code(400);
        $invitationError = 'Invalid invitation action.';
    } else {
        try {
            $cancel = $pdo->prepare(
                "UPDATE participation_requests pr
                 INNER JOIN studies s ON s.study_id = pr.study_id
                 SET pr.status = 'cancelled', pr.responded_at = NOW()
                 WHERE pr.request_id = ? AND pr.researcher_id = ?
                   AND s.researcher_id = ? AND pr.status = 'pending'"
            );
            $cancel->execute([$requestId, $researcherId, $researcherId]);

            if ($cancel->rowCount() === 1) {
                $_SESSION['sent_invitation_success'] = 'Pending invitation cancelled successfully.';
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: my-sent-requests.php');
                exit;
            }
            $invitationError = 'This invitation cannot be cancelled. It may have been answered already.';
        } catch (Throwable $exception) {
            error_log('Researcher invitation cancellation error: ' . $exception->getMessage());
            $invitationError = 'Unable to cancel the invitation. Please try again.';
        }
    }
}

$stmt = $pdo->prepare("
    SELECT
        pr.request_id,
        pr.study_id,
        pr.volunteer_id,
        CASE WHEN pr.status = 'accepted' THEN pr.message END AS message,
        pr.status AS request_status,
        pr.requested_at,
        pr.responded_at,

        s.title AS study_title,
        s.topic,
        s.status AS study_status,
        s.is_test,

        CASE WHEN pr.status = 'accepted' THEN v.first_name END AS volunteer_first_name,
        CASE WHEN pr.status = 'accepted' THEN v.last_name END AS volunteer_last_name,
        CASE WHEN pr.status = 'accepted' THEN COALESCE(vp.preferred_contact_method, 'email') END AS contact_method,
        CASE WHEN pr.status = 'accepted' AND COALESCE(vp.preferred_contact_method, 'email') = 'email'
            THEN v.email END AS volunteer_email,
        CASE WHEN pr.status = 'accepted' AND vp.preferred_contact_method = 'phone'
            THEN vp.phone_number END AS volunteer_phone

    FROM participation_requests pr

    INNER JOIN studies s
        ON pr.study_id = s.study_id

    INNER JOIN users v
        ON pr.volunteer_id = v.user_id
    LEFT JOIN volunteer_profiles vp
        ON vp.user_id = v.user_id

    WHERE pr.researcher_id = :researcher_id
      AND s.researcher_id = :study_researcher_id
      AND v.role = 'volunteer'

    ORDER BY pr.requested_at DESC, pr.request_id DESC
");

$stmt->execute([
    'researcher_id' => $researcherId,
    'study_researcher_id' => $researcherId
]);

$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalRequests = count($requests);

$pendingRequests = 0;
$acceptedRequests = 0;
$declinedRequests = 0;

foreach ($requests as $request) {

    switch ($request['request_status']) {

        case 'pending':
            $pendingRequests++;
            break;

        case 'accepted':
            $acceptedRequests++;
            break;

        case 'declined':
            $declinedRequests++;
            break;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Sent Invitations | Research Recruitment</title>
    <link rel="stylesheet" href="../../assets/css/site.css?v=2">
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <link rel="stylesheet" href="../../assets/css/my-sent-requests.css?v=2">
</head>
<body>
<header class="site-header">
    <div class="site-header__inner">
        <a class="brand" href="../../index.php" aria-label="Research Recruitment homepage">
            <span class="brand__mark">
                <img src="../../assets/images/WebsiteLogo.png" alt="" aria-hidden="true" width="795" height="301">
            </span>
        </a>
        <nav class="site-nav dashboard-nav" aria-label="Main navigation">
            <a href="academic-dashboard.php">Dashboard</a>
            <a href="my-studies.php">My studies</a>
            <a href="review-applications.php">Applications</a>
            <a href="find-volunteers.php">Find volunteers</a>
            <a href="my-sent-requests.php" aria-current="page">Invitations</a>
            <a href="../shared/profile.php">My profile</a>
            <form action="../../actions/account/logout.php" method="post" class="dashboard-logout">
                <input type="hidden" name="csrf_token" value="<?= escapeSentRequest($_SESSION['csrf_token']) ?>">
                <button type="submit" class="dashboard-logout__button">Log out</button>
            </form>
        </nav>
    </div>
</header>
<main class="page-shell sent-page">
    <section class="sent-hero">
        <div>
            <p class="eyebrow">YOUR RESEARCH WORKSPACE</p>
            <h1>Track your sent invitations</h1>
            <p>Welcome back, <?= escapeSentRequest($user['first_name']) ?>! Review invitations you have sent to volunteers and keep track of their responses.</p>
        </div>
        <a href="find-volunteers.php" class="btn btn--primary">Find volunteers</a>
    </section>

    <?php if ($invitationSuccess !== ''): ?>
        <div class="feedback feedback--success sent-feedback" role="status"><?= escapeSentRequest($invitationSuccess) ?></div>
    <?php endif; ?>
    <?php if ($invitationError !== ''): ?>
        <div class="feedback feedback--error sent-feedback" role="alert"><?= escapeSentRequest($invitationError) ?></div>
    <?php endif; ?>

    <section class="sent-section" aria-labelledby="sent-overview-heading">
        <div class="sent-section-head">
            <div>
                <p class="eyebrow">INVITATION OVERVIEW</p>
                <h2 id="sent-overview-heading">Your invitations at a glance</h2>
            </div>
            <span class="sent-subtle"><?= $totalRequests ?> total invitations</span>
        </div>
        <div class="sent-stats">
            <div class="sent-stat"><span>Total invitations</span><strong><?= $totalRequests ?></strong><small>Sent to volunteers</small></div>
            <div class="sent-stat"><span>Pending</span><strong><?= $pendingRequests ?></strong><small>Awaiting volunteer responses</small></div>
            <div class="sent-stat"><span>Accepted</span><strong><?= $acceptedRequests ?></strong><small>Invitations accepted</small></div>
            <div class="sent-stat"><span>Declined</span><strong><?= $declinedRequests ?></strong><small>Invitations declined</small></div>
        </div>
    </section>

    <section class="sent-section" aria-labelledby="sent-history-heading">
        <div class="sent-section-head">
            <div>
                <p class="eyebrow">INVITATION HISTORY</p>
                <h2 id="sent-history-heading">Invitations to your studies</h2>
            </div>
            <span class="sent-subtle">Newest invitations first</span>
        </div>
        <?php if (empty($requests)): ?>
            <div class="sent-empty">
                <h3>No invitations sent yet</h3>
                <p>You haven't invited any volunteers to participate in your research studies.</p>
                <a href="find-volunteers.php" class="btn btn--primary">Find volunteers</a>
            </div>
        <?php else: ?>
            <div class="sent-card-grid">
                <?php foreach ($requests as $request): ?>
                    <?php
                    $status = (string)$request['request_status'];
                    $statusClass = in_array($status, ['pending', 'accepted', 'declined', 'cancelled', 'withdrawn'], true)
                        ? $status
                        : 'other';
                    $accepted = $status === 'accepted';
                    $contactMethod = (string)($request['contact_method'] ?? 'email');
                    ?>
                    <article class="sent-card">
                        <div class="sent-card-head">
                            <div class="sent-tags">
                                <span class="sent-tag"><?= escapeSentRequest($request['topic']) ?></span>
                                <?php if ((int)$request['is_test'] === 1): ?>
                                    <span class="sent-tag sent-tag-muted">Fictional test study</span>
                                <?php endif; ?>
                            </div>
                            <span class="sent-status sent-status--<?= $statusClass ?>"><?= escapeSentRequest(ucfirst($status)) ?></span>
                        </div>
                        <h3><?= escapeSentRequest($request['study_title']) ?></h3>
                        <p class="sent-reference">Invitation #<?= (int)$request['request_id'] ?> · Volunteer #<?= (int)$request['volunteer_id'] ?></p>

                        <dl class="sent-facts">
                            <div><dt>Study ID</dt><dd>#<?= (int)$request['study_id'] ?></dd></div>
                            <div><dt>Study status</dt><dd><?= escapeSentRequest(ucfirst((string)$request['study_status'])) ?></dd></div>
                            <div><dt>Sent at</dt><dd><?= escapeSentRequest($request['requested_at']) ?></dd></div>
                            <?php if (!empty($request['responded_at'])): ?>
                                <div><dt><?= in_array($status, ['cancelled', 'withdrawn'], true) ? 'Updated at' : 'Responded at' ?></dt><dd><?= escapeSentRequest($request['responded_at']) ?></dd></div>
                            <?php endif; ?>
                        </dl>

                        <?php if ((int)$request['is_test'] === 1): ?>
                            <p class="sent-info">Fictional test study — no real recruitment or payment.</p>
                        <?php endif; ?>

                        <div class="sent-card-section">
                            <h4>Volunteer information</h4>
                            <?php if ($accepted): ?>
                                <div class="sent-contact">
                                    <strong>Volunteer contact details</strong>
                                    <p><?= escapeSentRequest($request['volunteer_first_name']) ?> <?= escapeSentRequest($request['volunteer_last_name']) ?></p>
                                    <p>Preferred contact: <?= escapeSentRequest(ucfirst($contactMethod)) ?></p>
                                    <?php if ($contactMethod === 'phone'): ?>
                                        <p>Phone: <?= escapeSentRequest($request['volunteer_phone'] ?: 'Not supplied') ?></p>
                                    <?php else: ?>
                                        <p>Email: <?= escapeSentRequest($request['volunteer_email'] ?: 'Not supplied') ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <p class="sent-private">Identity and contact details are private until the invitation is accepted.</p>
                            <?php endif; ?>
                        </div>

                        <div class="sent-card-section">
                            <h4>Invitation message</h4>
                            <?php if (!$accepted): ?>
                                <p>Invitation message hidden until acceptance.</p>
                            <?php elseif (!empty($request['message'])): ?>
                                <p class="sent-message"><?= escapeSentRequest($request['message']) ?></p>
                            <?php else: ?>
                                <p>No invitation message provided.</p>
                            <?php endif; ?>
                        </div>

                        <div class="sent-response sent-response--<?= $statusClass ?>">
                            <?php if ($status === 'pending'): ?>
                                Awaiting a response from the volunteer.
                            <?php elseif ($status === 'accepted'): ?>
                                The volunteer has accepted your invitation.
                            <?php elseif ($status === 'declined'): ?>
                                The volunteer has declined your invitation.
                            <?php elseif ($status === 'cancelled'): ?>
                                You cancelled this invitation before it was accepted.
                            <?php elseif ($status === 'withdrawn'): ?>
                                The volunteer withdrew from this accepted invitation. Their place is no longer reserved.
                            <?php else: ?>
                                Current response: <?= escapeSentRequest($status) ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($status === 'pending'): ?>
                            <form method="post" action="my-sent-requests.php"
                                  class="sent-cancel-form" data-sent-cancel-confirm
                                  onsubmit="return confirm('Cancel this pending invitation? The volunteer will no longer be able to accept it.');">
                                <input type="hidden" name="csrf_token" value="<?= escapeSentRequest($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">
                                <input type="hidden" name="action" value="cancel_pending">
                                <button type="submit" class="sent-cancel-button">Cancel invitation</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <aside class="sent-shortcuts">
        <div>
            <h2>Keep your recruitment organised</h2>
            <p>Find more volunteers, manage your studies or return to your dashboard.</p>
        </div>
        <div class="sent-shortcut-links">
            <a href="find-volunteers.php" class="btn sent-light-button">Find volunteers</a>
            <a href="my-studies.php" class="btn sent-light-button">My studies</a>
            <a href="academic-dashboard.php" class="btn sent-light-button">Dashboard</a>
        </div>
    </aside>
</main>
<dialog class="invite-dialog" id="cancel-invitation-dialog" aria-labelledby="cancel-invite-title" aria-describedby="cancel-invite-description">
    <div class="invite-dialog__head">
        <span class="invite-dialog__icon" aria-hidden="true">!</span>
        <div>
            <span class="invite-dialog__eyebrow">Confirm invitation action</span>
            <h2 id="cancel-invite-title">Cancel this invitation?</h2>
        </div>
        <button type="button" class="invite-dialog__close" data-invite-close aria-label="Close confirmation">&times;</button>
    </div>
    <p class="invite-dialog__label">Selected study</p>
    <p class="invite-dialog__study" data-invite-study></p>
    <p class="invite-dialog__description" id="cancel-invite-description">The pending invitation will be marked as cancelled. The volunteer will no longer be able to accept it.</p>
    <div class="invite-dialog__actions">
        <button type="button" class="invite-dialog__secondary" data-invite-close>Keep invitation</button>
        <button type="button" class="invite-dialog__danger" data-invite-confirm>Yes, cancel invitation</button>
    </div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('cancel-invitation-dialog');
    if (!dialog || typeof dialog.showModal !== 'function' ||
        typeof HTMLFormElement.prototype.requestSubmit !== 'function') {
        return;
    }

    const studyName = dialog.querySelector('[data-invite-study]');
    let selectedForm = null;
    let confirmedForm = null;

    document.querySelectorAll('[data-sent-cancel-confirm]').forEach(form => {
        form.removeAttribute('onsubmit');
        form.addEventListener('submit', event => {
            if (confirmedForm === form) {
                return;
            }

            event.preventDefault();
            if (dialog.open) {
                return;
            }

            selectedForm = form;
            studyName.textContent = form.closest('.sent-card')
                ?.querySelector('h3')?.textContent?.trim() || 'Selected study';
            dialog.showModal();
        });
    });

    dialog.querySelector('[data-invite-confirm]').addEventListener('click', () => {
        if (!selectedForm) {
            return;
        }

        confirmedForm = selectedForm;
        selectedForm = null;
        confirmedForm.requestSubmit();
    });

    dialog.querySelectorAll('[data-invite-close]').forEach(button => {
        button.addEventListener('click', () => dialog.close());
    });

    dialog.addEventListener('click', event => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', () => {
        selectedForm = null;
    });
})();
</script>
<footer class="site-footer">
    <div class="site-footer__inner">
        <span>© <?= date('Y') ?> Research Recruitment · KV6014 university project</span>
        <div class="site-footer__items" aria-label="Site information">
            <span>Privacy Policy</span><span>Contact</span><span>Terms</span>
        </div>
    </div>
</footer>
</body>
</html>
