-- ArenaOS: Sample User Accounts
-- For localhost testing and academic assessment only.

INSERT INTO `users`
    (`full_name`, `email`, `password_hash`, `role`, `status`)
VALUES
(
    'ArenaOS Administrator',
    'admin@arenaos.com',
    '$2y$12$MPHtIbws8cTVGRZnh9uG4evSVGLtWhBaDQVke85LCCejTm/gXAAkW',
    'admin',
    'active'
),
(
    'Adam Hakim',
    'user1@arenaos.com',
    '$2y$12$yhDBfmmEGrSZEaSPxIIhau/Ty6g6j0zc65qpuZ0cKYhuv.leEomhe',
    'customer',
    'active'
),
(
    'Aiman Faris',
    'user2@arenaos.com',
    '$2y$12$JHr8Rk/DGbw0NA0SBaX77OrRYMv77wPanbIzZtmYbFpKdPSEdCJWa',
    'customer',
    'active'
);