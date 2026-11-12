-- Map one database job to one Trello card. Multiple jobs may share a card.
-- Apply once to databases that already have the earlier schema.

CREATE TABLE job_trello_cards (
                                job_id BIGINT UNSIGNED PRIMARY KEY,
                                trello_board_id VARCHAR(64) NOT NULL,
                                trello_card_id VARCHAR(64) NOT NULL,
                                linked_via VARCHAR(30) NOT NULL DEFAULT 'manual',
                                linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                    ON UPDATE CURRENT_TIMESTAMP,

                                CONSTRAINT fk_job_trello_cards_job
                                    FOREIGN KEY (job_id) REFERENCES jobs(id)
                                        ON DELETE CASCADE,

                                INDEX idx_job_trello_cards_trello_card
                                    (trello_board_id, trello_card_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
