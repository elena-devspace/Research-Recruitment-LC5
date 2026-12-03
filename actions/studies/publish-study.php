<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/core/auth.php';

$user = requireRole('academic');
$pdo = getConnection();

function e($value): string {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$studyId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!is_int($studyId)) {
    http_response_code(400);
    exit('Invalid study ID.');
}

$stmt = $pdo->prepare(
    "SELECT s.*, ap.verification_status
     FROM studies s
     INNER JOIN academic_profiles ap
         ON ap.user_id = s.researcher_id
     WHERE s.study_id = ?
       AND s.researcher_id = ?
     LIMIT 1"
);

$stmt->execute([
    $studyId,
    $user['user_id']
]);

$study = $stmt->fetch();

if (!$study) {
    http_response_code(404);
    exit('Study not found or access denied.');
}

if ($study['verification_status'] !== 'verified') {
    http_response_code(403);
    exit('Your researcher account must be verified before publishing.');
}

if ($study['status'] !== 'draft') {
    http_response_code(403);
    exit('Only draft studies can be published.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$issues = [];

$required = [
    'title',
    'topic',
    'aim',
    'description',
    'participation_tasks',
    'eligibility_requirements',
    'participation_format'
];

foreach ($required as $field) {
    if (trim((string)($study[$field] ?? '')) === '') {
        $issues[] = 'Missing information: ' .
            str_replace('_', ' ', $field);
    }
}

foreach ([
    'start_date',
    'end_date',
    'application_deadline'
] as $field) {
    if (empty($study[$field])) {
        $issues[] = 'A valid ' .
            str_replace('_', ' ', $field) .
            ' is required before publication.';
    }
}

if (
    !empty($study['start_date']) &&
    !empty($study['end_date']) &&
    $study['start_date'] > $study['end_date']
) {
    $issues[] = 'The study dates are inconsistent.';
}

if (
    !empty($study['application_deadline']) &&
    !empty($study['end_date']) &&
    $study['application_deadline'] > $study['end_date']
) {
    $issues[] = 'The application deadline is after the end date.';
}

$today = (new DateTimeImmutable(
    'today',
    new DateTimeZone('Europe/London')
))->format('Y-m-d');

foreach ([
    'start_date' => 'The study start date is in the past.',
    'end_date' => 'The study end date has passed.',
    'application_deadline' => 'The application deadline has passed.'
] as $field => $message) {
    if (
        !empty($study[$field]) &&
        $study[$field] < $today
    ) {
        $issues[] = $message;
    }
}

if (
    in_array(
        $study['participation_format'],
        ['in_person', 'hybrid'],
        true
    ) &&
    trim((string)$study['location']) === ''
) {
    $issues[] = 'A study location is required.';
}

if ((float)$study['reimbursement_amount'] < 0) {
    $issues[] = 'Reimbursement cannot be negative.';
}

$error = '';
$participationFormat = match ((string) ($study['participation_format'] ?? '')) {
    'in_person' => 'In person',
    'online' => 'Online',
    'hybrid' => 'Hybrid',
    default => 'Not specified'
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? null;

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        http_response_code(403);
        $error = 'Invalid request. Refresh the page.';

    } elseif (!empty($issues)) {
        $error = 'The study is not ready for publication.';

    } else {
        try {
            $update = $pdo->prepare(
                "UPDATE studies s
                 INNER JOIN academic_profiles ap
                     ON ap.user_id = s.researcher_id
                 SET s.status = 'open'
                 WHERE s.study_id = ?
                   AND s.researcher_id = ?
                   AND s.status = 'draft'
                   AND ap.verification_status = 'verified'"
            );

            $update->execute([
                $studyId,
                $user['user_id']
            ]);

            if ($update->rowCount() === 1) {
                $_SESSION['published_study_id'] = $studyId;

                $_SESSION['csrf_token'] =
                    bin2hex(random_bytes(32));

                header('Location: ../../pages/researcher/my-studies.php');
                exit;
            }

            $error = 'Study could not be published.';

        } catch (Throwable $exception) {
            error_log(
                'Study publication failed: ' .
                $exception->getMessage()
            );

            $error = 'Unable to publish study.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Publish Research Study | Research Recruitment</title>
    <link rel="stylesheet" href="../../assets/css/site.css?v=logo-20261202b">
    <link rel="stylesheet" href="../../assets/css/dashboard.css">
    <link rel="stylesheet" href="../../assets/css/publish-study.css?v=figma-1">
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
            <a href="../../pages/researcher/academic-dashboard.php">Dashboard</a>
            <a href="../../pages/researcher/my-studies.php" aria-current="page">My studies</a>
            <a href="../../pages/researcher/review-applications.php">Applications</a>
            <a href="../../pages/researcher/find-volunteers.php">Find volunteers</a>
            <a href="../../pages/researcher/my-sent-requests.php">Invitations</a>
            <a href="../../pages/shared/profile.php">My profile</a>
            <form action="../../actions/account/logout.php" method="post" class="dashboard-logout">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <button type="submit" class="dashboard-logout__button">Log out</button>
            </form>
        </nav>
    </div>
</header>

<main class="page-shell publish-page">
    <a class="publish-back" href="../../pages/researcher/my-studies.php">&larr; Back to my research studies</a>

    <section class="publish-hero" aria-labelledby="publish-title">
        <div class="publish-hero__copy">
            <span class="eyebrow">Your research workspace</span>
            <h1 id="publish-title">Publish a research study</h1>
            <p>Review your study details and publication requirements before making your research available to volunteers.</p>
        </div>
        <span class="publish-hero__pill">Draft study</span>
    </section>

    <?php if ($error !== ''): ?>
        <div class="feedback feedback--error publish-feedback" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="publish-overview-heading">
        <div>
            <span class="eyebrow">Publication review</span>
            <h2>Study details at a glance</h2>
        </div>
        <p>Check that the right study is selected.</p>
    </div>

    <div class="publish-overview">
        <section class="publish-card" aria-labelledby="publish-study-heading">
            <div class="publish-card__top">
                <span class="publish-label">Selected research study</span>
                <div class="publish-tags">
                    <?php if ((int) ($study['is_test'] ?? 0) === 1): ?>
                        <span class="publish-tag">Fictional test study</span>
                    <?php endif; ?>
                    <span class="publish-tag publish-tag--draft">Draft</span>
                </div>
            </div>
            <h3 id="publish-study-heading"><?= e($study['title']) ?></h3>
            <p class="publish-card__id">Study #<?= (int) $studyId ?> &middot; Not yet published</p>

            <dl class="publish-details">
                <div><dt>Research topic</dt><dd><?= e($study['topic'] ?? 'Not specified') ?></dd></div>
                <div><dt>Participation format</dt><dd><?= e($participationFormat) ?></dd></div>
                <div><dt>Start date</dt><dd><?= e($study['start_date'] ?? 'Not set') ?></dd></div>
                <div><dt>End date</dt><dd><?= e($study['end_date'] ?? 'Not set') ?></dd></div>
                <div><dt>Application deadline</dt><dd><?= e($study['application_deadline'] ?? 'Not set') ?></dd></div>
                <div><dt>Researcher verification</dt><dd>Verified</dd></div>
            </dl>
            <?php if ((int) ($study['is_test'] ?? 0) === 1): ?>
                <div class="publish-note">This is a fictional test study. It must not be used for real recruitment or payments.</div>
            <?php endif; ?>
        </section>

        <aside class="publish-side-card" aria-label="Publication workflow">
            <span class="publish-side-card__eyebrow">Publication checklist</span>
            <h3>Before you publish</h3>
            <div class="publish-side-step"><span>01</span><p>Check the study information and eligibility requirements</p></div>
            <div class="publish-side-step"><span>02</span><p>Confirm that all study dates are valid</p></div>
            <div class="publish-side-step"><span>03</span><p>Publish to make the study available for recruitment</p></div>
        </aside>
    </div>

    <?php if (!empty($issues)): ?>
        <section class="publish-status publish-status--attention" aria-labelledby="publish-requirements-title" role="alert">
            <div class="publish-status__head">
                <span class="publish-status__symbol" aria-hidden="true">!</span>
                <div>
                    <span class="eyebrow">Action required</span>
                    <h2 id="publish-requirements-title">This study isn't ready to publish</h2>
                    <p>Update the following information before trying again.</p>
                </div>
            </div>
            <ul class="publish-issue-list">
                <?php foreach ($issues as $issue): ?>
                    <li><?= e($issue) ?></li>
                <?php endforeach; ?>
            </ul>
            <div class="publish-actions">
                <a class="btn btn--primary" href="../../pages/researcher/edit-study.php?id=<?= (int) $studyId ?>">Edit study</a>
                <a class="btn publish-btn--secondary" href="../../pages/researcher/my-studies.php">Back to my studies</a>
            </div>
        </section>
    <?php else: ?>
        <section class="publish-status publish-status--ready" aria-labelledby="publish-ready-title">
            <div class="publish-status__head">
                <span class="publish-status__symbol" aria-hidden="true">✓</span>
                <div>
                    <span class="eyebrow">Ready for publication</span>
                    <h2 id="publish-ready-title">Your study has passed the publication checks</h2>
                    <p>Once published, your study will be marked as open and can appear in volunteer study searches.</p>
                </div>
            </div>
            <div class="publish-actions">
                <form method="post" action="publish-study.php?id=<?= (int) $studyId ?>">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <button class="btn btn--primary" type="submit">Confirm publication</button>
                </form>
                <a class="btn publish-btn--secondary" href="../../pages/researcher/my-studies.php">Cancel &amp; return to my studies</a>
            </div>
        </section>
    <?php endif; ?>

    <section class="publish-shortcuts">
        <div>
            <h2>Keep your research organised</h2>
            <p>Review other studies, create a new draft or return to your dashboard.</p>
        </div>
        <div class="publish-shortcuts__links">
            <a class="btn publish-btn--secondary" href="../../pages/researcher/my-studies.php">My studies</a>
            <a class="btn publish-btn--secondary" href="../../pages/researcher/create-study.php">Create study</a>
            <a class="btn publish-btn--secondary" href="../../pages/researcher/academic-dashboard.php">Dashboard</a>
        </div>
    </section>
</main>

<footer class="site-footer">
    <div class="site-footer__inner">
        <span>© 2026 Research Recruitment &middot; KV6014 university project</span>
        <div class="site-footer__items" aria-label="Additional information">
            <span>Privacy Policy</span><span>Contact</span><span>Terms</span>
        </div>
    </div>
</footer>
</body>
</html>
