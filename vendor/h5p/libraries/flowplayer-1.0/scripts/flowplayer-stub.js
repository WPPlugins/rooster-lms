/**
 * Rooster LMS: the Flash fallback of H5P Audio (Flowplayer 3.2, Flash) is removed; no current browser runs Flash.
 * H5P Audio still declares this library and checks for a player, so the function stays and returns none: a browser
 * that cannot play the file natively shows no player instead of a Flash object.
 */
window.flowplayer = function () {
	return undefined;
};
