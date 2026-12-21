-- Run ONCE on the database to speed up /api/xvideos/search.
--
-- The title column is TEXT with no index, so LIKE '%term%' scans all rows of xvideos_videos.
-- A FULLTEXT index lets searchVideos() use MATCH(title) AGAINST (... IN BOOLEAN MODE) instead.
-- On a large table (2M+ rows) building the index takes some minutes. Run it in a low-traffic window.
--
-- MySQL 5.6+ / InnoDB, and MariaDB 10.0.5+:
ALTER TABLE `xvideos_videos` ADD FULLTEXT KEY `ft_xvideos_title` (`title`);
