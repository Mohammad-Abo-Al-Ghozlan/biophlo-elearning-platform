# Frontend route inventory

Source: `src/data/pageInventory.ts` on `main`, inspected 2026-12-02. These are implemented frontend routes, not evidence of working backend services. Payment-specific screens are listed solely for inventory completeness and are excluded from the current backend scope. Some concrete example URLs will require parameterized routing during integration.

## Public (37)

| Page | Route | Group | Purpose | Backend scope |
|---|---|---|---|---|
| Home | `/` | Main pages | Discover BIOPHLO biology learning. | In scope; contract to confirm |
| Course Catalog | `/courses` | Main pages | Find the right biology course by topic, level, and exam board. | In scope; contract to confirm |
| Course details | `/courses/cell-structure-and-function` | Main pages | Review outcomes, curriculum, instructor, pricing, and learner feedback. Action: Add to cart. | In scope; contract to confirm |
| Subjects | `/subjects` | Main pages | Explore biology by subject area. | In scope; contract to confirm |
| Curricula and exam boards | `/curricula` | Main pages | Browse content aligned to leading curricula and exam boards. | In scope; contract to confirm |
| Grades and levels | `/grades` | Main pages | Choose learning designed for your current grade and level. | In scope; contract to confirm |
| About BIOPHLO | `/about` | Main pages | Why BIOPHLO makes complex biology clear, visual, and memorable. | In scope; contract to confirm |
| About the Instructor | `/instructor` | Main pages | Meet Dr. Ola and her teaching approach. | In scope; contract to confirm |
| Pricing and subscriptions | `/pricing` | Main pages | Straightforward plans for every learning goal. | Deferred (commerce) |
| Free Resources | `/resources` | Main pages | Study guides, diagrams, revision notes, and worksheets. | In scope; contract to confirm |
| Resource details | `/resources/cell-division-study-guide` | Main pages | Preview and download the cell division study guide. Action: Save resource. | In scope; contract to confirm |
| Past papers | `/past-papers` | Main pages | Practice with curriculum-aligned papers and mark schemes. | In scope; contract to confirm |
| Video library | `/videos` | Main pages | Watch focused biology explainers and worked examples. | In scope; contract to confirm |
| Video details | `/videos/cellular-respiration` | Main pages | A concise visual lesson on cellular respiration. | In scope; contract to confirm |
| Frequently asked questions | `/faq` | Main pages | Answers about courses, access, payments, and learning support. | In scope; contract to confirm |
| Contact us | `/contact` | Main pages | Talk to the BIOPHLO team. | In scope; contract to confirm |
| Support | `/support` | Main pages | Get help with learning, billing, or your account. | In scope; contract to confirm |
| Certificate verification | `/verify-certificate` | Main pages | Verify the authenticity of a BIOPHLO certificate. | In scope; contract to confirm |
| Sign up | `/auth/sign-up` | Authentication | Create your learner account. | In scope; contract to confirm |
| Log in | `/auth/login` | Authentication | Continue your BIOPHLO journey. | In scope; contract to confirm |
| Verify email | `/auth/verify-email` | Authentication | Confirm your email address to activate your account. | In scope; contract to confirm |
| Forgot password | `/auth/forgot-password` | Authentication | Request a secure password reset link. | In scope; contract to confirm |
| Reset password | `/auth/reset-password` | Authentication | Choose a strong new password. | In scope; contract to confirm |
| Two-factor authentication | `/auth/two-factor` | Authentication | Enter the verification code from your authenticator. | In scope; contract to confirm |
| Account recovery | `/auth/recovery` | Authentication | Recover access with a saved recovery code. | In scope; contract to confirm |
| Shopping cart | `/cart` | Checkout | Review courses before checkout. | Deferred (commerce) |
| Checkout | `/checkout` | Checkout | Complete billing details and payment securely. | Deferred (commerce) |
| Payment successful | `/checkout/success` | Checkout | Your enrollment is ready. | Deferred (commerce) |
| Payment failed | `/checkout/failed` | Checkout | No payment was taken. Review the details and try again. | Deferred (commerce) |
| Privacy policy | `/legal/privacy` | Legal and system | How BIOPHLO collects, uses, and protects personal data. | In scope; contract to confirm |
| Terms and conditions | `/legal/terms` | Legal and system | The terms that apply when using BIOPHLO. | In scope; contract to confirm |
| Refund and cancellation policy | `/legal/refunds` | Legal and system | Eligibility, timelines, and the refund process. | Deferred (commerce) |
| Cookie policy | `/legal/cookies` | Legal and system | How cookies support essential and optional site features. | In scope; contract to confirm |
| Accessibility statement | `/legal/accessibility` | Legal and system | Our commitment to inclusive learning. | In scope; contract to confirm |
| Page not found | `/404` | Legal and system | The page you requested does not exist. | System UI / error contract |
| Access denied | `/403` | Legal and system | Your account cannot access this page. | System UI / error contract |
| Service unavailable | `/maintenance` | Legal and system | BIOPHLO is receiving a short scheduled update. | System UI / error contract |

## Student (27)

| Page | Route | Group | Purpose | Backend scope |
|---|---|---|---|---|
| Student dashboard | `/student` | Overview | Your learning plan, momentum, and next best action. | In scope; contract to confirm |
| My courses | `/student/courses` | Learning | All active, saved, and completed courses. | In scope; contract to confirm |
| My course details | `/student/courses/cell-structure-and-function` | Learning | Course progress, modules, assessments, and resources. | In scope; contract to confirm |
| Course player | `/student/learn/cell-structure-and-function` | Learning | Watch lessons, read transcripts, take notes, and move through the course. | In scope; contract to confirm |
| Cobots: Robots as Teammates | `/student/learn/cobots-robots-as-teammates` | Learning | Complete Ola's connected microlearning course inside your BIOPHLO dashboard. | In scope; contract to confirm |
| Digital Citizenship for Schools | `/student/learn/digital-citizenship-for-schools` | Learning | Explore the connected multi-lesson course inside your BIOPHLO dashboard. | In scope; contract to confirm |
| Course modules and lessons | `/student/courses/cell-structure-and-function/modules` | Learning | A complete view of modules, lessons, and completion state. | In scope; contract to confirm |
| Progress and results | `/student/progress` | Progress | Track course completion, study time, and learning trends. | In scope; contract to confirm |
| Attempts and scores | `/student/attempts` | Progress | Review quiz and assessment attempts in detail. | In scope; contract to confirm |
| Achievements and badges | `/student/achievements` | Progress | Celebrate milestones and discover the next badge. | In scope; contract to confirm |
| Badges and rewards | `/student/certificates` | Progress | See earned badges, track reward thresholds, and discover what unlocks next. | In scope; non-payment rewards only |
| Badge details | `/student/certificates/BIO-2026-10482` | Progress | Review the milestone, earning criteria, and rewards connected to this badge. | In scope; non-payment rewards only |
| Announcements | `/student/announcements` | Communication | Important updates from BIOPHLO and instructors. | In scope; contract to confirm |
| Course Q&A | `/student/qa` | Communication | Ask course questions and follow instructor answers. | In scope; contract to confirm |
| Messages | `/student/messages` | Communication | Private learning conversations with your instructor and support. | In scope; contract to confirm |
| Notifications | `/student/notifications` | Communication | Course, account, and billing notifications. | In scope; contract to confirm |
| Orders and billing | `/student/billing` | Billing | Review purchases, invoices, and payment status. | Deferred (commerce) |
| Order and invoice details | `/student/billing/invoice/BIO-10482` | Billing | Line items, taxes, billing details, and receipt. | Deferred (commerce) |
| My subscription | `/student/subscription` | Billing | Plan details, renewal date, and billing controls. | Deferred (commerce) |
| Saved resources | `/student/saved` | Library | Your saved study guides, videos, and past papers. | In scope; contract to confirm |
| My profile | `/student/profile` | Account | Personal details, avatar, and communication preferences. | In scope; contract to confirm |
| Learning preferences | `/student/preferences` | Account | Tune reminders, study goals, and content preferences. | In scope; contract to confirm |
| Security and devices | `/student/security` | Account | Password, two-factor authentication, and trusted devices. | In scope; contract to confirm |
| Two-factor authentication setup | `/student/security/two-factor` | Account | Protect your account with an authenticator app. | In scope; contract to confirm |
| Active sessions and login history | `/student/security/sessions` | Account | Review and revoke devices with account access. | In scope; contract to confirm |
| Support requests | `/student/support` | Support | Create and track requests to the support team. | In scope; contract to confirm |
| Support request details | `/student/support/BIO-2847` | Support | Conversation, status, and history for request BIO-2847. | In scope; contract to confirm |

## Admin (72)

| Page | Route | Group | Purpose | Backend scope |
|---|---|---|---|---|
| Admin dashboard overview | `/admin` | Overview | Platform health, learners, revenue, and actions. | In scope; contract to confirm |
| Users | `/admin/users` | User management | Search and manage every platform account. Action: Add user. | In scope; contract to confirm |
| User details | `/admin/users/layla-hassan` | User management | Profile, access, activity, enrollments, and account controls. | In scope; contract to confirm |
| Students | `/admin/students` | User management | Manage learners, cohorts, and course access. Action: Add student. | In scope; contract to confirm |
| Instructors | `/admin/instructors` | User management | Manage teaching profiles and assigned courses. Action: Add instructor. | In scope; contract to confirm |
| Administrators | `/admin/administrators` | User management | Control administrative accounts and access. Action: Invite administrator. | In scope; contract to confirm |
| Roles and permissions | `/admin/roles` | User management | Define reusable roles with precise capabilities. Action: Create role. | In scope; contract to confirm |
| Cohorts and learner groups | `/admin/cohorts` | User management | Group learners for assignments, reporting, and access. Action: Create cohort. | In scope; contract to confirm |
| Courses | `/admin/courses` | Course management | Create, organize, publish, and monitor courses. Action: Create course. | In scope; contract to confirm |
| Course editor | `/admin/courses/new` | Course management | Build a complete course with curriculum, commerce, access, and publishing controls. Action: Save course. | In scope; contract to confirm |
| Course preview | `/admin/courses/cell-structure-and-function/preview` | Course management | Review the learner experience before publishing. | In scope; contract to confirm |
| Articulate packages | `/admin/articulate` | Course management | Manage imported Storyline and Rise packages. Action: Upload package. | In scope; contract to confirm |
| Package upload and configuration | `/admin/articulate/upload` | Course management | Upload, validate, configure, and version an Articulate package. | In scope; contract to confirm |
| Subjects | `/admin/subjects` | Course management | Manage the platform subject taxonomy. Action: Add subject. | In scope; contract to confirm |
| Curricula and exam boards | `/admin/curricula` | Course management | Manage exam boards, curricula, and regional alignment. Action: Add curriculum. | In scope; contract to confirm |
| Grades and levels | `/admin/grades` | Course management | Manage grade bands, levels, and ordering. Action: Add level. | In scope; contract to confirm |
| Categories | `/admin/categories` | Course management | Organize catalog discovery and merchandising. Action: Add category. | In scope; contract to confirm |
| Prerequisites | `/admin/prerequisites` | Course management | Define course entry requirements and equivalencies. Action: Add prerequisite. | In scope; contract to confirm |
| Enrollments and access | `/admin/enrollments` | Course management | Grant, revoke, schedule, and audit learner access. Action: Enroll learners. | In scope; contract to confirm |
| Student progress | `/admin/student-progress` | Course management | Inspect engagement and completion by learner and course. | In scope; contract to confirm |
| Attempts and scores | `/admin/attempts` | Course management | Review assessment attempts, grading, and exceptions. | In scope; contract to confirm |
| Achievements and badges | `/admin/achievements` | Course management | Create milestone criteria and badge artwork. Action: Create badge. | In scope; non-payment rewards only |
| Badge reward rules | `/admin/badge-rewards` | Course management | Choose how many badges unlock a free course, discount, resource, or custom learner reward. Action: Create reward rule. | In scope; non-payment rewards only |
| Student badge records | `/admin/student-badges` | Course management | Review earned badges, reward eligibility, and learner redemptions. Action: Award badge. | In scope; non-payment rewards only |
| Orders and payments | `/admin/orders` | Commerce | Monitor transactions, payment status, and fulfillment. | Deferred (commerce) |
| Order details | `/admin/orders/BIO-10482` | Commerce | Transaction, customer, line items, and payment timeline. | Deferred (commerce) |
| Subscriptions | `/admin/subscriptions` | Commerce | Manage active plans, renewals, and payment exceptions. | Deferred (commerce) |
| Pricing plans | `/admin/pricing-plans` | Commerce | Build subscription plans, benefits, prices, and availability. Action: Create plan. | Deferred (commerce) |
| Refunds and cancellations | `/admin/refunds` | Commerce | Review requests, eligibility, approvals, and history. | Deferred (commerce) |
| Website content overview | `/admin/content` | Website and content | Manage public content, freshness, and publishing state. | In scope; contract to confirm |
| Home page content | `/admin/content/home` | Website and content | Edit landing-page copy, media, links, and section visibility. | In scope; contract to confirm |
| Static pages | `/admin/content/pages` | Website and content | Manage public information and legal pages. Action: Create page. | In scope; contract to confirm |
| Navigation menus | `/admin/content/navigation` | Website and content | Arrange header, footer, and account navigation. | In scope; contract to confirm |
| Header and navbar settings | `/admin/content/header` | Website and content | Configure announcements, actions, and header behavior. | In scope; contract to confirm |
| Footer settings | `/admin/content/footer` | Website and content | Configure footer columns, contact details, and legal links. | In scope; contract to confirm |
| Branding, logo and favicon | `/admin/content/branding` | Website and content | Manage brand assets, colors, and browser identity. | In scope; contract to confirm |
| Media library | `/admin/media` | Website and content | Organize, search, inspect, and reuse media files. Action: Upload media. | In scope; contract to confirm |
| Free resources | `/admin/resources` | Website and content | Create and publish downloadable learning resources. Action: Add resource. | In scope; contract to confirm |
| Past papers | `/admin/past-papers` | Website and content | Manage papers, mark schemes, sessions, and curricula. Action: Add paper. | In scope; contract to confirm |
| Video library | `/admin/videos` | Website and content | Manage public videos, metadata, captions, and visibility. Action: Add video. | In scope; contract to confirm |
| Frequently asked questions | `/admin/faq` | Website and content | Organize and publish helpful answers. Action: Add question. | In scope; contract to confirm |
| Testimonials | `/admin/testimonials` | Website and content | Review, approve, and feature learner stories. Action: Add testimonial. | In scope; contract to confirm |
| Contact information | `/admin/content/contact` | Website and content | Manage public contact channels and office hours. | In scope; contract to confirm |
| SEO and social sharing settings | `/admin/content/seo` | Website and content | Control metadata, indexing, canonical URLs, and social cards. | In scope; contract to confirm |
| Announcements | `/admin/announcements` | Communication and support | Draft, target, schedule, and publish announcements. Action: New announcement. | In scope; contract to confirm |
| Course Q&A and moderation | `/admin/qa` | Communication and support | Moderate questions, answers, flags, and response times. | In scope; contract to confirm |
| Messages and moderation | `/admin/messages` | Communication and support | Review escalated conversations and policy flags. | In scope; contract to confirm |
| Contact inquiries | `/admin/contact-inquiries` | Communication and support | Triage and resolve messages from the public website. | In scope; contract to confirm |
| Support requests | `/admin/support` | Communication and support | Assign, prioritize, and resolve learner tickets. | In scope; contract to confirm |
| Notification templates | `/admin/notification-templates` | Communication and support | Manage in-app and push notification content. | In scope; contract to confirm |
| Email templates | `/admin/email-templates` | Communication and support | Edit transactional email content and previews. | In scope; contract to confirm |
| Analytics overview | `/admin/analytics` | Analytics | Monitor acquisition, learning, commerce, and retention. | In scope; contract to confirm |
| Acquisition reports | `/admin/analytics/acquisition` | Analytics | Understand visitor sources and conversion quality. | In scope; contract to confirm |
| Enrollment reports | `/admin/analytics/enrollments` | Analytics | Analyze enrollments by course, cohort, and channel. | In scope; contract to confirm |
| Revenue reports | `/admin/analytics/revenue` | Analytics | Analyze gross sales, discounts, refunds, and net revenue. | Deferred (commerce) |
| Completion and engagement reports | `/admin/analytics/completion` | Analytics | Measure completion, activity, and lesson engagement. | In scope; contract to confirm |
| Course performance reports | `/admin/analytics/courses` | Analytics | Compare course outcomes, ratings, and commercial performance. | In scope; contract to confirm |
| Report export center | `/admin/analytics/exports` | Analytics | Create, schedule, and download report exports. Action: Create export. | In scope; contract to confirm |
| Security overview | `/admin/security` | Security and operations | Review account protection, threats, and policy coverage. | In scope; contract to confirm |
| Suspicious login events | `/admin/security/logins` | Security and operations | Investigate unusual authentication activity. | In scope; contract to confirm |
| Active sessions and devices | `/admin/security/sessions` | Security and operations | Inspect and revoke active platform sessions. | In scope; contract to confirm |
| Audit logs | `/admin/security/audit-logs` | Security and operations | Search immutable records of administrative actions. | In scope; contract to confirm |
| Data retention settings | `/admin/settings/data-retention` | Security and operations | Configure retention periods and deletion workflows. | In scope; contract to confirm |
| Import and export | `/admin/settings/import-export` | Security and operations | Move structured platform data with validation and history. | In scope; contract to confirm |
| Localization and translations | `/admin/settings/localization` | Security and operations | Manage locales, translated strings, and fallbacks. | In scope; contract to confirm |
| Payment integration settings | `/admin/settings/payments` | Security and operations | Configure payment providers, currencies, tax, and webhooks. | Deferred (commerce) |
| Email service settings | `/admin/settings/email` | Security and operations | Configure sender identities, delivery, and suppression rules. | In scope; contract to confirm |
| Storage and CDN settings | `/admin/settings/storage` | Security and operations | Configure media storage, delivery, and upload limits. | In scope; contract to confirm |
| SCORM, xAPI and LRS settings | `/admin/settings/scorm` | Security and operations | Configure learning package standards and activity reporting. | In scope; contract to confirm |
| Analytics and monitoring integrations | `/admin/settings/monitoring` | Security and operations | Connect analytics, error tracking, and uptime tools. | In scope; contract to confirm |
| General platform settings | `/admin/settings/general` | Security and operations | Configure platform identity, defaults, and regional behavior. | In scope; contract to confirm |
| Maintenance and system status | `/admin/settings/system-status` | Security and operations | Control maintenance mode and communicate system health. | In scope; contract to confirm |

