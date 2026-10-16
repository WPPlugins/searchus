<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Built-in offensive words hidden from live search suggestions (SERP > Live Search > Offensive words).
 * English only. Matched as whole words, so "class" or "Scunthorpe" are never caught.
 * Words with common innocent shop uses are left out on purpose (e.g. nude as a colour, bastard file,
 * magna cum laude, blue tits, Moby Dick, Maine Coon); merchants can add those to Blocked words.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * @return string[] Lowercase words.
 */
function fw_si_live_offensive_words(): array {
	return [
		// Profanity.
		'fuck', 'fucks', 'fucked', 'fucker', 'fuckers', 'fucking', 'fuckin', 'motherfucker', 'motherfuckers',
		'shit', 'shits', 'shitty', 'bullshit', 'horseshit',
		'ass', 'asses', 'asshole', 'assholes', 'arsehole', 'jackass', 'dumbass',
		'bitch', 'bitches', 'bitchy',
		'cunt', 'cunts', 'twat', 'twats',
		'dickhead', 'dickheads', 'cocksucker', 'cocksuckers',
		'pussy', 'pussies',
		'wanker', 'wankers', 'bollocks',
		'piss', 'douchebag', 'douchebags', 'goddamn',
		'slut', 'sluts', 'slutty', 'whore', 'whores',
		// Sexual / adult.
		'porn', 'porno', 'xxx', 'blowjob', 'blowjobs', 'handjob', 'handjobs', 'jizz', 'milf', 'hentai',
		'titties', 'dildo', 'dildos', 'anal',
		'rape', 'rapist', 'rapists',
		// Slurs.
		'nigger', 'niggers', 'nigga', 'niggas',
		'faggot', 'faggots', 'fag', 'fags',
		'retard', 'retards', 'retarded',
		'spic', 'spics', 'chink', 'chinks', 'kike', 'kikes', 'gook', 'gooks',
		'wetback', 'wetbacks', 'towelhead', 'towelheads', 'raghead', 'ragheads',
		'tranny', 'trannies', 'dyke', 'dykes', 'paki', 'pakis',
	];
}
