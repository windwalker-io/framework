CREATE TABLE `seats`
(
    `room_id` binary(16) NOT NULL,
    `number`  int(11) NOT NULL DEFAULT 0,
    `area`    varchar(255) DEFAULT NULL,
    `guest`   varchar(255) DEFAULT NULL,
    `ticket`  varbinary(16) NOT NULL,
    PRIMARY KEY (`room_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `seats` (`room_id`, `number`, `area`, `guest`, `ticket`)
VALUES (x'018f0000000070008000000000000001', 0, 'left', 'Simon', x'018f000000007000800000000000000a'),
       (x'018f0000000070008000000000000001', 1, 'left', 'Asika', x'018f000000007000800000000000000b');
