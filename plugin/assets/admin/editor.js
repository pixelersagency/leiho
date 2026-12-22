/**
 * Leiho — éditeur visuel.
 *
 * Sidebar gauche : onglets Pages / Structure. La structure vient du bridge
 * (sections annotées sur la page réelle) ; une section adossée à une ligne de
 * flexible content (data-leiho-layout) est déplaçable, duplicable, supprimable.
 * L'inspecteur de droite n'affiche que les champs de la sélection courante.
 * Plusieurs posts peuvent cohabiter sur une page (la page elle-même + les
 * globaux type « Réglages du site » portés par le header/footer).
 *
 * Mode formulaire (vue Collections) : tous les champs de l'entrée ouverte,
 * sans aperçu, dans le volet de droite. app-content.js choisit l'entrée et
 * passe par window.LeihoEditor (open, close, isDirty, discard) ; l'éditeur
 * annonce ses enregistrements par l'événement leiho:entry-changed.
 *
 * Vanilla JS + apis WordPress (wp.apiFetch, wp.media, wp.editor).
 */
( function () {
	'use strict';

	var cfg = window.LeihoConfig || {};
	var apiFetch = window.wp && window.wp.apiFetch;
	var __ = wp.i18n.__, _n = wp.i18n._n, sprintf = wp.i18n.sprintf;

	if ( ! apiFetch || ! document.getElementById( 'leiho-editor' ) ) {
		return;
	}

	// Langue de wp-admin pour les dates (et non une locale figée).
	var LOCALE = ( function () {
		var lang = document.documentElement.lang || undefined;
		try {
			new Intl.DateTimeFormat( lang );
			return lang;
		} catch ( e ) {
			return undefined; // Balise de langue invalide : locale du navigateur.
		}
	} )();

	// Mode formulaire (vue Collections) : tous les champs d'une entrée, sans
	// aperçu du site, quel que soit son type.
	var FORM = 'form' === cfg.mode;

	// Langues : chaque appel /leiho/v1/ part dans la langue éditée (lecture,
	// enregistrement, liste des contenus et leurs adresses préfixées).
	var I18N = cfg.i18n && cfg.i18n.enabled ? cfg.i18n : null;
	if ( I18N ) {
		apiFetch.use( function ( options, next ) {
			if ( state.locale && options.path && 0 === options.path.indexOf( '/leiho/v1/' ) && ! /[?&]locale=/.test( options.path ) ) {
				options = Object.assign( {}, options, {
					path: options.path + ( options.path.indexOf( '?' ) === -1 ? '?' : '&' ) + 'locale=' + encodeURIComponent( state.locale ),
				} );
			}
			return next( options );
		} );
	}

	var PER_PAGE = 50;
	var AUTOSAVE_MS = 2000;
	var HISTORY_MAX = 50;

	/* ------------------------------------------------------------------ *
	 * État
	 * ------------------------------------------------------------------ */

	var state = {
		bridgeNs: '', // « leiho », ou « okno » pour un bridge d'avant le renommage.
		posts: [], // liste /posts (contenus éditables).
		postsPage: 1,
		postsTotalPages: 1,
		postsSearch: '',
		post: null, // page principale ouverte.
		schemas: {}, // postId (string) -> schéma.
		fields: {}, // "postId:path" -> champ (top-level), enrichi _post/_group.
		dirtyByPost: {}, // postId -> { path: valeur }.
		structuralDirty: {}, // "postId:path" -> true (conteneur : structure modifiée).
		knownFields: {}, // "postId:path[.i.sub…]" -> { refresh } annoncés par le bridge.
		sections: [], // bridge v3 : [{ id, label, layout, fields }].
		structureStale: false, // structure modifiée localement : l'aperçu est en retard.
		selection: 'page', // 'page' | id de section | 'row:post:path:index'.
		bridgeReady: false,
		bridgeVersion: 0,
		handshakeTimer: null,
		pingTimer: null,
		frameToken: 0, // Chargement en cours de l'iframe (les pings d'un ancien chargement s'arrêtent).
		// Contenu pas encore sur le site : montré dans la page d'un contenu publié
		// du même type ({ id, title, preview_url }), que le bridge lui rattache.
		standIn: null,
		adoptSent: false,
		standInWarned: false,
		deployId: cfg.activeDeploy || '',
		deployPollTimer: null,
		tinymceIds: [],
		history: { stack: [], index: -1, muted: false },
		draftTimer: null,
		uid: 0,
		frameUrl: '', // Dernière URL annoncée par le bridge (navigation client comprise).
		pendingField: cfg.initialField || '', // Lien profond : champ à ouvrir au premier handshake.
		saving: false,
		// Langue éditée (Collections avec plusieurs langues) : vide = langue par défaut.
		locale: '',
		fieldErrors: {}, // "postId:path" -> code d'erreur renvoyé par le dernier enregistrement.
		publishing: false, // Clic sur « Publier » en cours (son save n'arme pas la minuterie).
		auto: {
			pending: false, // Changements enregistrés, pas encore publiés.
			dueAt: 0, // Échéance de la publication automatique (ms).
			armedAt: 0,
			timer: null,
			ticker: null, // Compte à rebours affiché.
			beaconSent: false, // Publication envoyée en quittant l'onglet.
		},
	};

	// Publication automatique : réglage coché, mode qui publie, droit de publier.
	var AUTO = cfg.autoDeploy && cfg.canDeploy && cfg.driverConfigured && ! cfg.liveMode ? cfg.autoDeploy : null;

	var els = {
		root: document.getElementById( 'leiho-editor' ),
		theme: document.getElementById( 'leiho-theme' ),
		title: document.getElementById( 'leiho-current-title' ),
		tabPages: document.getElementById( 'leiho-tab-pages' ),
		tabStructure: document.getElementById( 'leiho-tab-structure' ),
		pagesList: document.getElementById( 'leiho-pages-list' ),
		structureTree: document.getElementById( 'leiho-structure-tree' ),
		frame: document.getElementById( 'leiho-frame' ),
		frameWrap: document.getElementById( 'leiho-frame-wrap' ),
		framePlaceholder: document.getElementById( 'leiho-frame-placeholder' ),
		frameHelp: document.getElementById( 'leiho-frame-help' ),
		panel: document.getElementById( 'leiho-panel' ),
		save: document.getElementById( 'leiho-save' ),
		publish: document.getElementById( 'leiho-publish' ),
		banner: document.getElementById( 'leiho-deploy-banner' ),
		undo: document.getElementById( 'leiho-undo' ),
		redo: document.getElementById( 'leiho-redo' ),
		tabHistory: document.getElementById( 'leiho-tab-history' ),
		historyList: document.getElementById( 'leiho-history-list' ),
		saveState: document.getElementById( 'leiho-save-state' ),
		status: document.getElementById( 'leiho-status' ),
		locale: document.getElementById( 'leiho-locale' ),
		translate: document.getElementById( 'leiho-translate' ),
		openVisual: document.getElementById( 'leiho-open-visual' ),
		openSite: document.getElementById( 'leiho-open-site' ),
		historyToggle: document.getElementById( 'leiho-history-toggle' ),
		entryBack: document.getElementById( 'leiho-entry-back' ),
	};

	/* ------------------------------------------------------------------ *
	 * Utilitaires
	 * ------------------------------------------------------------------ */

	function debounce( fn, ms ) {
		var t;
		return function () {
			var args = arguments;
			clearTimeout( t );
			t = setTimeout( function () {
				fn.apply( null, args );
			}, ms );
		};
	}

	function uid( prefix ) {
		state.uid += 1;
		return 'leiho-' + prefix + '-' + state.uid;
	}

	function clone( value ) {
		return value === undefined ? value : JSON.parse( JSON.stringify( value ) );
	}

	/**
	 * Icônes en SVG inline plutôt qu'en police Dashicons : une police qui ne
	 * charge pas (plugin qui la déscharge, fichier absent) rendait des carrés
	 * « tofu » larges qui débordaient sur les libellés.
	 */
	var ICON_PATHS = {
		page: 'M6 2h7l5 5v15H6z M13 2v5h5',
		section: 'M3 5h18 M3 12h18 M3 19h12',
		folder: 'M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
		chevron: 'M9 5l7 7-7 7',
		desktop: 'M3 4h18v12H3z M8 20h8 M12 16v4',
		tablet: 'M6 3h12v18H6z M11 18h2',
		mobile: 'M8 2h8v20H8z M11 19h2',
		back: 'M15 5l-7 7 7 7',
		undo: 'M9 7l-5 5 5 5 M4 12h10a5 5 0 0 1 0 10h-3',
		redo: 'M15 7l5 5-5 5 M20 12H10a5 5 0 0 0 0 10h3',
		moon: 'M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z',
		sparkle: 'M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z M19 17l.7 2 2 .7-2 .7-.7 2-.7-2-2-.7 2-.7z',
		sun: 'M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7z M12 3v2 M12 19v2 M3 12h2 M19 12h2 M5.6 5.6l1.4 1.4 M17 17l1.4 1.4 M5.6 18.4L7 17 M17 7l1.4-1.4',
	};

	function icon( name, size ) {
		var svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		// Flèches et chevrons : miroir en droite à gauche (CSS .leiho-icon--dir).
		svg.setAttribute( 'class', { chevron: 1, back: 1, undo: 1, redo: 1 }[ name ] ? 'leiho-icon leiho-icon--dir' : 'leiho-icon' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'width', size || 15 );
		svg.setAttribute( 'height', size || 15 );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '1.8' );
		svg.setAttribute( 'stroke-linecap', 'round' );
		svg.setAttribute( 'stroke-linejoin', 'round' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );

		( ICON_PATHS[ name ] || '' ).split( ' M' ).forEach( function ( d, i ) {
			var path = document.createElementNS( 'http://www.w3.org/2000/svg', 'path' );
			path.setAttribute( 'd', 0 === i ? d : 'M' + d );
			svg.appendChild( path );
		} );

		return svg;
	}

	function fieldKey( postId, path ) {
		return String( postId ) + ':' + path;
	}

	function markDirty( postId, path, value ) {
		postId = String( postId );
		if ( ! state.dirtyByPost[ postId ] ) {
			state.dirtyByPost[ postId ] = {};
		}
		state.dirtyByPost[ postId ][ path ] = value;
		delete state.fieldErrors[ fieldKey( postId, path ) ];
		scheduleDraft();
	}

	function isDirty() {
		return Object.keys( state.dirtyByPost ).some( function ( postId ) {
			return Object.keys( state.dirtyByPost[ postId ] ).length > 0;
		} );
	}

	function confirmLoseChanges() {
		return ! isDirty() || window.confirm( __( 'You have unsaved changes. Continuing will discard them. Continue?', 'leiho' ) );
	}

	function dirtyCount() {
		return Object.keys( state.dirtyByPost ).reduce( function ( total, postId ) {
			return total + Object.keys( state.dirtyByPost[ postId ] ).length;
		}, 0 );
	}

	function setButtons() {
		els.save.disabled = ! isDirty() || state.saving;
		// Site qui lit le contenu en direct : enregistrer = mettre en ligne.
		els.publish.hidden = !! cfg.liveMode || ! cfg.canDeploy;
		els.publish.disabled = ! state.post || ! cfg.canDeploy || ! cfg.driverConfigured;
		els.publish.title = ! cfg.driverConfigured
			? __( 'No publishing method is set up in the settings.', 'leiho' )
			: '';
		if ( els.saveState ) {
			var count = dirtyCount();
			els.saveState.classList.toggle( 'is-dirty', count > 0 );
			els.saveState.textContent = ! state.post
				? ''
				: state.saving
				? __( 'Saving…', 'leiho' )
				: count
				? /* translators: %d: number of unsaved changes. */
				  sprintf( _n( '%d unsaved change', '%d unsaved changes', count, 'leiho' ), count )
				: cfg.liveMode
				? __( 'Everything is live', 'leiho' )
				: __( 'Everything is saved', 'leiho' );
			// Abrégé quand la barre manque de place : le texte entier au survol.
			els.saveState.title = els.saveState.textContent;
		}
		if ( els.undo ) {
			els.undo.disabled = state.history.index <= 0;
		}
		if ( els.redo ) {
			els.redo.disabled = state.history.index < 0 || state.history.index >= state.history.stack.length - 1;
		}
	}

	var liveRegion = document.createElement( 'div' );
	liveRegion.className = 'screen-reader-text';
	liveRegion.setAttribute( 'aria-live', 'polite' );
	liveRegion.setAttribute( 'role', 'status' );
	document.body.appendChild( liveRegion );

	function announceToScreenReader( message ) {
		liveRegion.textContent = '';
		setTimeout( function () {
			liveRegion.textContent = message;
		}, 50 );
	}

	function toast( message, isError ) {
		var el = document.createElement( 'div' );
		el.className = 'leiho-toast' + ( isError ? ' leiho-toast-error' : '' );
		el.textContent = message;
		document.body.appendChild( el );
		announceToScreenReader( message );
		setTimeout( function () {
			el.classList.add( 'leiho-toast-visible' );
		}, 10 );
		setTimeout( function () {
			el.classList.remove( 'leiho-toast-visible' );
			setTimeout( function () {
				el.remove();
			}, 300 );
		}, 4000 );
	}

	/* ------------------------------------------------------------------ *
	 * Historique local : annuler / rétablir (E2)
	 * ------------------------------------------------------------------ */

	// Instantané des valeurs éditables + du dirty. Suffisant : l'éditeur ne
	// modifie jamais la structure d'un schéma, seulement des valeurs.
	function snapshot() {
		var values = {};
		Object.keys( state.fields ).forEach( function ( key ) {
			var field = state.fields[ key ];
			values[ key ] = { value: clone( field.value ), meta: clone( field.meta ) };
		} );
		return JSON.stringify( {
			values: values,
			dirty: state.dirtyByPost,
			structural: state.structuralDirty,
		} );
	}

	function pushHistory() {
		if ( state.history.muted ) {
			return;
		}
		var snap = snapshot();
		if ( state.history.stack[ state.history.index ] === snap ) {
			return;
		}
		state.history.stack = state.history.stack.slice( 0, state.history.index + 1 );
		state.history.stack.push( snap );
		if ( state.history.stack.length > HISTORY_MAX ) {
			state.history.stack.shift();
		}
		state.history.index = state.history.stack.length - 1;
		setButtons();
	}

	var pushHistoryDebounced = debounce( pushHistory, 400 );

	function resetHistory() {
		state.history = { stack: [], index: -1, muted: false };
		pushHistory();
	}

	function restore( snap ) {
		var data = JSON.parse( snap );
		Object.keys( data.values ).forEach( function ( key ) {
			var field = state.fields[ key ];
			if ( field ) {
				field.value = clone( data.values[ key ].value );
				field.meta = clone( data.values[ key ].meta );
			}
		} );
		state.dirtyByPost = clone( data.dirty );
		state.structuralDirty = clone( data.structural );
		renderInspector();
		renderStructure();
		hydrateFrame();
		setButtons();
		scheduleDraft();
	}

	function undo() {
		if ( state.history.index <= 0 ) {
			return;
		}
		state.history.index -= 1;
		restore( state.history.stack[ state.history.index ] );
		announceToScreenReader( __( 'Change undone.', 'leiho' ) );
	}

	function redo() {
		if ( state.history.index >= state.history.stack.length - 1 ) {
			return;
		}
		state.history.index += 1;
		restore( state.history.stack[ state.history.index ] );
		announceToScreenReader( __( 'Change redone.', 'leiho' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Brouillon local (E2) : rien n'est écrit en base sans action explicite,
	 * mais un onglet fermé ne perd plus le travail en cours.
	 * ------------------------------------------------------------------ */

	/** Brouillons gardés au plus une semaine. */
	var DRAFT_MAX_AGE = 7 * 24 * 3600 * 1000;

	/**
	 * Texte d'un HTML, lu dans un document inerte : un innerHTML sur un élément
	 * de la page chargerait ses images et lancerait leurs gestionnaires (onerror).
	 */
	function htmlText( html ) {
		return new DOMParser().parseFromString( '<body>' + String( html || '' ) + '</body>', 'text/html' ).body.textContent || '';
	}

	function draftKey( postId ) {
		return 'leiho-draft-' + ( cfg.draftScope ? cfg.draftScope + '-' : '' ) + postId + ( state.locale ? '-' + state.locale : '' );
	}

	function scheduleDraft() {
		clearTimeout( state.draftTimer );
		state.draftTimer = setTimeout( writeDraft, AUTOSAVE_MS );
	}

	function writeDraft() {
		if ( ! state.post ) {
			return;
		}
		var schema = state.schemas[ String( state.post.id ) ];
		try {
			if ( ! isDirty() ) {
				window.localStorage.removeItem( draftKey( state.post.id ) );
				return;
			}
			window.localStorage.setItem(
				draftKey( state.post.id ),
				JSON.stringify( {
					revision: schema ? schema.revision : '',
					savedAt: Date.now(),
					dirty: state.dirtyByPost,
					structural: state.structuralDirty,
				} )
			);
		} catch ( e ) {
			/* Stockage plein ou indisponible : le garde beforeunload reste. */
		}
	}

	function readDraft( postId ) {
		try {
			var raw = window.localStorage.getItem( draftKey( postId ) );
			var draft = raw ? JSON.parse( raw ) : null;
			if ( draft && ( ! draft.savedAt || Date.now() - draft.savedAt > DRAFT_MAX_AGE ) ) {
				window.localStorage.removeItem( draftKey( postId ) );
				return null;
			}
			return draft;
		} catch ( e ) {
			return null;
		}
	}

	function clearDraft( postId ) {
		try {
			window.localStorage.removeItem( draftKey( postId ) );
		} catch ( e ) {
			/* rien à faire. */
		}
	}

	// Réapplique un brouillon sur les schémas chargés.
	function applyDraft( draft ) {
		Object.keys( draft.dirty || {} ).forEach( function ( postId ) {
			Object.keys( draft.dirty[ postId ] ).forEach( function ( path ) {
				var value = draft.dirty[ postId ][ path ];
				var field = state.fields[ fieldKey( postId, path ) ];
				if ( field ) {
					field.value = clone( value );
				}
				markDirty( postId, path, value );
			} );
		} );
		state.structuralDirty = clone( draft.structural || {} );
	}

	/* ------------------------------------------------------------------ *
	 * postMessage vers/depuis le bridge
	 * ------------------------------------------------------------------ */

	function postToFrame( message ) {
		if ( FORM || ! els.frame.contentWindow || ! cfg.frontOrigin ) {
			return;
		}
		// Un site encore équipé du bridge d'Okno parle « okno » : on lui répond
		// dans sa langue (voir la réception ci-dessous).
		message.ns = state.bridgeNs || 'leiho';
		els.frame.contentWindow.postMessage( message, cfg.frontOrigin );
	}

	window.addEventListener( 'message', function ( event ) {
		if ( event.origin !== cfg.frontOrigin ) {
			return;
		}
		if ( ! els.frame.contentWindow || event.source !== els.frame.contentWindow ) {
			return;
		}
		var data = event.data;
		if ( ! data || ( data.ns !== 'leiho' && data.ns !== 'okno' ) ) {
			return;
		}
		state.bridgeNs = data.ns;

		if ( 'ready' === data.type ) {
			onBridgeReady( data );
		} else if ( 'fieldFocus' === data.type ) {
			onFieldFocusFromFrame( String( data.postId ), data.path );
		} else if ( 'sectionFocus' === data.type ) {
			selectNode( data.id, { fromFrame: true } );
		} else if ( 'navigate' === data.type ) {
			onNavigateFromFrame( data );
		} else if ( 'managedFocus' === data.type ) {
			showManaged( data );
		} else if ( 'cloakTimeout' === data.type ) {
			toast( __( 'The preview loaded without your content: the handshake did not complete.', 'leiho' ), true );
		}
	} );

	/**
	 * E1 : un clic sur un lien dans l'aperçu bascule l'éditeur sur la page
	 * correspondante — se déplacer dans son site est le geste le plus naturel
	 * de l'édition visuelle, il était purement et simplement bloqué.
	 */
	function onNavigateFromFrame( data ) {
		var target;
		try {
			target = new URL( data.href );
		} catch ( e ) {
			return;
		}
		if ( ! /^https?:$/.test( target.protocol ) ) {
			return;
		}
		if ( data.external ) {
			/* translators: %s: URL of the external link. */
			if ( window.confirm( sprintf( __( 'This link leaves the site (%s). Open it in a new tab?', 'leiho' ), data.href ) ) ) {
				window.open( data.href, '_blank', 'noopener' );
			}
			return;
		}

		var post = findPostByPath( data.path );
		if ( post ) {
			if ( state.post && post.id === state.post.id ) {
				return;
			}
			if ( confirmLoseChanges() ) {
				openPost( post );
			}
			return;
		}

		// Page inconnue de Leiho (hors post types configurés, ou URL non mappée) :
		// on recharge quand même l'aperçu dessus pour ne pas bloquer la visite.
		toast( __( 'This page can’t be edited with Leiho — preview only.', 'leiho' ) );
		loadFrame( data.href );
	}

	/**
	 * Un clic sur un contenu géré ailleurs (menu, liste, produit) : on explique
	 * où le modifier au lieu de ne rien faire.
	 */
	/** Noms lisibles des fournisseurs de contenu courants (clé data-leiho-managed). */
	var MANAGED_PROVIDERS = {
		wordpress: 'WordPress',
		menu: __( 'WordPress menus', 'leiho' ),
		acf: 'ACF',
		woocommerce: 'WooCommerce',
		jetengine: 'JetEngine',
	};

	function managedLabel( provider ) {
		var name = MANAGED_PROVIDERS[ provider ] || provider || 'WordPress';
		/* translators: %s: name of the tool that manages this content (e.g. WooCommerce). */
		return sprintf( __( 'Managed in %s', 'leiho' ), name );
	}

	function showManaged( data ) {
		state.selection = 'managed';
		renderStructure();
		els.panel.innerHTML = '';

		var card = document.createElement( 'div' );
		card.className = 'leiho-managed';

		var title = document.createElement( 'h2' );
		title.textContent = data.label || managedLabel( data.provider );
		card.appendChild( title );

		var text = document.createElement( 'p' );
		text.textContent = __( 'This content doesn’t come from a field on this page: it’s edited on its own WordPress screen. Changes made there will show up here once saved.', 'leiho' );
		card.appendChild( text );

		// On n'ouvre que des écrans de ce wp-admin : l'URL vient du HTML du site,
		// elle ne doit pas pouvoir envoyer l'éditeur n'importe où.
		var url = null;
		try {
			url = data.editUrl ? new URL( data.editUrl, cfg.wpOrigin ) : null;
		} catch ( e ) {
			url = null;
		}
		if ( url && url.origin === cfg.wpOrigin ) {
			var link = document.createElement( 'a' );
			link.className = 'leiho-btn';
			link.href = url.href;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = __( 'Open the edit screen', 'leiho' );
			card.appendChild( link );
		}

		els.panel.appendChild( card );
	}

	function normalizePath( path ) {
		if ( ! path ) {
			return '/';
		}
		var clean = path.split( '?' )[ 0 ].split( '#' )[ 0 ];
		if ( clean.length > 1 && '/' === clean.charAt( clean.length - 1 ) ) {
			clean = clean.slice( 0, -1 );
		}
		return clean || '/';
	}

	function findPostByPath( path ) {
		var wanted = normalizePath( path );
		return state.posts.find( function ( post ) {
			return [ post.preview_url, post.front_url ].some( function ( url ) {
				if ( ! url ) {
					return false;
				}
				try {
					return normalizePath( new URL( url ).pathname ) === wanted;
				} catch ( e ) {
					return false;
				}
			} );
		} );
	}

	function onBridgeReady( data ) {
		state.bridgeReady = true;
		state.bridgeVersion = data.version || 1;
		clearTimeout( state.handshakeTimer );
		clearInterval( state.pingTimer );
		els.frameHelp.hidden = true;

		// Brouillon montré dans la page modèle : on demande d'abord au bridge de
		// rattacher la page au brouillon, et on attend son annonce suivante. La
		// page modèle elle-même n'est jamais éditée d'ici.
		if ( state.standIn && state.post && data.posts && data.posts[ String( state.standIn.id ) ] ) {
			var from = String( state.standIn.id );
			if ( state.bridgeVersion >= 6 ) {
				if ( ! state.adoptSent ) {
					state.adoptSent = true;
					postToFrame( { type: 'adopt', from: from, to: String( state.post.id ) } );
				}
				return;
			}
			var posts = Object.assign( {}, data.posts );
			delete posts[ from ];
			data = Object.assign( {}, data, { posts: posts } );
			if ( ! state.standInWarned ) {
				state.standInWarned = true;
				toast( __( 'To preview drafts in the page of another entry, update leiho-bridge.js on the site (version 6).', 'leiho' ), true );
			}
		}

		// Navigation client (pushState d'une app React, Next…) : le site a changé
		// de page sans recharger l'iframe. On bascule l'éditeur sur ce contenu.
		if ( data.url && state.post && samePageChanged( state.frameUrl, data.url ) ) {
			state.frameUrl = data.url;
			var landed = findPostByPath( new URL( data.url ).pathname );
			if ( landed && landed.id !== state.post.id ) {
				if ( isDirty() ) {
					writeDraft();
					toast( __( 'Your changes to the previous page were kept as an unsaved draft.', 'leiho' ) );
				}
				// Le handshake sera rejoué une fois le schéma de la nouvelle page
				// chargé : sinon elle serait prise pour un contenu « global ».
				openPost( landed, { keepFrame: true, ready: data } );
				return;
			}
		} else if ( data.url ) {
			state.frameUrl = data.url;
		}

		state.knownFields = {};
		var announcedPosts = data.posts || {};
		Object.keys( announcedPosts ).forEach( function ( postId ) {
			( announcedPosts[ postId ] || [] ).forEach( function ( f ) {
				state.knownFields[ fieldKey( postId, f.path ) ] = { refresh: !! f.refresh, ratio: f.ratio || 0 };
			} );
		} );

		state.sections = ( data.sections || [] ).map( function ( section, i ) {
			// Libellé par défaut composé ici (le bridge ne connaît pas la langue de wp-admin).
			if ( ! section.label ) {
				section.label =
					'header' === section.auto
						? __( 'Header', 'leiho' )
						: 'footer' === section.auto
						? __( 'Footer', 'leiho' )
						: /* translators: %d: position of the section on the page. */
						  sprintf( __( 'Section %d', 'leiho' ), i + 1 );
			}
			return section;
		} );

		// Posts annoncés mais pas encore chargés : les globaux (header, footer…).
		var missing = Object.keys( announcedPosts ).filter( function ( postId ) {
			return ! state.schemas[ postId ];
		} );

		Promise.all(
			missing.map( function ( postId ) {
				return apiFetch( { path: '/leiho/v1/schema/' + postId } )
					.then( function ( schema ) {
						indexSchema( schema, { global: true } );
					} )
					.catch( function () {
						/* Pas la permission ou post inconnu : champs non éditables. */
					} );
			} )
		).then( function () {
			renderStructure();
			renderInspector();
			hydrateFrame();
			pushHistory();

			// Lien profond (?field=…) : on ouvre le champ demandé une seule fois.
			if ( state.pendingField && state.post ) {
				var target = state.pendingField;
				state.pendingField = '';
				onFieldFocusFromFrame( String( state.post.id ), target );
				postToFrame( { type: 'focusField', postId: String( state.post.id ), path: target } );
			}
		} );
	}

	function samePageChanged( before, after ) {
		try {
			var a = new URL( before, window.location.href );
			var b = new URL( after );
			return normalizePath( a.pathname ) !== normalizePath( b.pathname );
		} catch ( e ) {
			return false;
		}
	}

	/* ------------------------------------------------------------------ *
	 * Schémas et valeurs
	 * ------------------------------------------------------------------ */

	function indexSchema( schema, options ) {
		var postId = String( schema.post_id );
		schema._global = !! ( options && options.global );
		state.schemas[ postId ] = schema;
		schema.groups.forEach( function ( group ) {
			group.fields.forEach( function ( field ) {
				field._post = postId;
				field._group = group.title;
				state.fields[ fieldKey( postId, field.path ) ] = field;
			} );
		} );
	}

	/** Sous-champs applicables : ceux du layout pour une ligne de flexible. */
	function rowSubs( def, row ) {
		if ( 'flexible_content' !== def.type ) {
			return def.sub_fields || [];
		}
		var layout = ( def.layouts || [] ).find( function ( l ) {
			return l.name === ( row && row._layout );
		} );
		return layout ? layout.sub_fields : [];
	}

	function layoutOf( def, row ) {
		return ( def.layouts || [] ).find( function ( l ) {
			return l.name === ( row && row._layout );
		} );
	}

	// Valeur « affichable » d'un champ simple pour l'aperçu. null = rien à pousser.
	function displayValue( def, value, meta ) {
		meta = meta || {};
		switch ( def.type ) {
			case 'image':
			case 'file':
				return meta.url || '';
			case 'wysiwyg':
				// Contenu principal : seulement le HTML rendu par WordPress
				// (renderMainContent), pas le texte brut de l'éditeur.
				if ( 'full' === def.toolbar ) {
					return meta.rendered !== undefined ? meta.rendered : null;
				}
				return meta.rendered !== undefined ? meta.rendered : value || '';
			case 'gallery':
				// Bridge 6 : la galerie se refait en direct ; avant, rechargement.
				if ( state.bridgeVersion < 6 ) {
					return null;
				}
				return ( meta.items || [] ).map( function ( item ) {
					return {
						id: item.id,
						url: item.preview || item.url || '',
						alt: item.alt || '',
						width: item.preview ? item.width || 0 : 0,
						height: item.preview ? item.height || 0 : 0,
					};
				} );
			case 'select':
				return def.options && def.options[ value ] !== undefined ? def.options[ value ] : value || '';
			case 'post_object':
				return meta.label || '';
			case 'link':
				return value && 'object' === typeof value ? value : { url: value || '' };
			case 'true_false':
			case 'relationship':
			case 'taxonomy':
			case 'repeater':
			case 'group':
			case 'clone':
			case 'flexible_content':
				return null;
			default:
				return value === null || value === undefined ? '' : String( value );
		}
	}

	/**
	 * Parcourt un champ et ses descendants, en émettant les chemins pointés
	 * exactement tels que le bridge les attend (rep.0.sous, group.sous).
	 */
	function walkField( def, value, meta, basePath, emit ) {
		if ( 'repeater' === def.type || 'flexible_content' === def.type ) {
			( value || [] ).forEach( function ( row, i ) {
				var rowMeta = ( meta || [] )[ i ] || {};
				rowSubs( def, row ).forEach( function ( sub ) {
					walkField( sub, row[ sub.path ], rowMeta[ sub.path ], basePath + '.' + i + '.' + sub.path, emit );
				} );
			} );
			return;
		}

		if ( 'group' === def.type || 'clone' === def.type ) {
			( def.sub_fields || [] ).forEach( function ( sub ) {
				walkField( sub, ( value || {} )[ sub.path ], ( meta || {} )[ sub.path ], basePath + '.' + sub.path, emit );
			} );
			return;
		}

		if ( false === def.supported ) {
			return;
		}

		var display = displayValue( def, value, meta );
		if ( null !== display ) {
			emit( basePath, display, def.type );
		}
	}

	function hydrateFrame() {
		var values = {};
		Object.keys( state.schemas ).forEach( function ( postId ) {
			var bucket = ( values[ postId ] = {} );
			state.schemas[ postId ].groups.forEach( function ( group ) {
				group.fields.forEach( function ( field ) {
					if ( false === field.supported ) {
						return;
					}
					walkField( field, field.value, field.meta, field.path, function ( path, v, type ) {
						bucket[ path ] = { value: v, fieldType: type };
					} );
				} );
			} );
		} );
		postToFrame( { type: 'init', values: values } );

		// Brouillon dans la page modèle : son contenu, rendu par WordPress.
		var content = state.standIn && state.post ? state.fields[ fieldKey( String( state.post.id ), '_content' ) ] : null;
		if ( content && ! ( content.meta && undefined !== content.meta.rendered ) ) {
			renderMainContent( content );
		}
	}

	/** Mise à jour d'aperçu immédiate (sans l'anti-rebond partagé de pushPreview). */
	function sendFieldUpdate( postId, path, value, fieldType ) {
		var known = state.knownFields[ fieldKey( postId, path ) ];
		if ( ! state.bridgeReady || ! known || known.refresh ) {
			return;
		}
		postToFrame( { type: 'fieldUpdate', postId: postId, path: path, value: value, fieldType: fieldType } );
	}

	/**
	 * Contenu principal rendu par WordPress tel que le site le recevra
	 * (blocs, galeries, shortcodes, embeds), puis envoyé à l'aperçu. Rien
	 * n'est enregistré.
	 */
	var renderSeq = 0;
	function renderMainContent( field ) {
		if ( FORM || ! field ) {
			return;
		}
		var seq = ++renderSeq;
		apiFetch( { path: '/leiho/v1/render/' + field._post, method: 'POST', data: { html: field.value || '' } } )
			.then( function ( res ) {
				if ( seq !== renderSeq || ! res || 'string' !== typeof res.html ) {
					return;
				}
				field.meta = Object.assign( {}, field.meta || {}, { rendered: res.html } );
				sendFieldUpdate( field._post, field.path, res.html, 'wysiwyg' );
			} )
			.catch( function () {
				/* Aperçu seulement : l'enregistrement dira s'il y a un problème. */
			} );
	}
	var renderMainContentSoon = debounce( renderMainContent, 400 );

	var pushPreview = debounce( function ( postId, path, value, fieldType ) {
		if ( ! state.bridgeReady ) {
			return;
		}
		var known = state.knownFields[ fieldKey( postId, path ) ];
		if ( ! known || known.refresh ) {
			return;
		}
		postToFrame( {
			type: 'fieldUpdate',
			postId: postId,
			path: path,
			value: value,
			fieldType: fieldType,
		} );
	}, 120 );

	function previewUpdate( topField, def, path, value, meta ) {
		if ( state.structuralDirty[ fieldKey( topField._post, topField.path ) ] ) {
			return; // La structure a bougé : l'aperçu sera rechargé après save.
		}
		var display = displayValue( def, value, meta );
		if ( null === display ) {
			return;
		}
		pushPreview( topField._post, path, display, def.type );
	}

	/* ------------------------------------------------------------------ *
	 * Onglets, liste des pages
	 * ------------------------------------------------------------------ */

	function switchTab( tab ) {
		var tabs = {
			pages: [ els.tabPages, els.pagesList ],
			structure: [ els.tabStructure, els.structureTree ],
			history: [ els.tabHistory, els.historyList ],
		};
		Object.keys( tabs ).forEach( function ( name ) {
			var pair = tabs[ name ];
			if ( ! pair[ 0 ] || ! pair[ 1 ] ) {
				return;
			}
			var on = name === tab;
			pair[ 0 ].classList.toggle( 'active', on );
			pair[ 0 ].setAttribute( 'aria-selected', on ? 'true' : 'false' );
			pair[ 1 ].hidden = ! on;
		} );
		if ( 'history' === tab ) {
			renderHistory();
		}
	}

	els.tabPages.setAttribute( 'role', 'tab' );
	els.tabStructure.setAttribute( 'role', 'tab' );
	els.tabPages.setAttribute( 'aria-controls', 'leiho-pages-list' );
	els.tabStructure.setAttribute( 'aria-controls', 'leiho-structure-tree' );
	els.pagesList.setAttribute( 'role', 'tabpanel' );
	els.pagesList.setAttribute( 'aria-label', __( 'Site pages', 'leiho' ) );
	els.structureTree.setAttribute( 'role', 'tabpanel' );
	els.structureTree.setAttribute( 'aria-label', __( 'Page structure', 'leiho' ) );
	if ( els.tabPages.parentElement ) {
		els.tabPages.parentElement.setAttribute( 'role', 'tablist' );
	}

	els.tabPages.addEventListener( 'click', function () {
		switchTab( 'pages' );
	} );
	els.tabStructure.addEventListener( 'click', function () {
		switchTab( 'structure' );
	} );
	if ( els.tabHistory ) {
		els.tabHistory.setAttribute( 'role', 'tab' );
		els.tabHistory.setAttribute( 'aria-controls', 'leiho-history-list' );
		els.historyList.setAttribute( 'role', 'tabpanel' );
		els.historyList.setAttribute( 'aria-label', __( 'Page history', 'leiho' ) );
		els.tabHistory.addEventListener( 'click', function () {
			switchTab( 'history' );
		} );
	}

	/**
	 * Liste paginée et cherchée côté serveur : un site de milliers de contenus
	 * reste navigable.
	 */
	function loadPosts( options ) {
		options = options || {};
		var page = options.append ? state.postsPage + 1 : 1;

		return apiFetch( {
			path:
				'/leiho/v1/posts?per_page=' +
				PER_PAGE +
				'&page=' +
				page +
				'&search=' +
				encodeURIComponent( state.postsSearch ),
			parse: false,
		} )
			.then( function ( response ) {
				state.postsTotalPages = Number( response.headers.get( 'X-WP-TotalPages' ) || 1 );
				state.postsPage = page;
				return response.json();
			} )
			.then( function ( posts ) {
				state.posts = options.append ? state.posts.concat( posts ) : posts;
				renderPagesTab();

				if ( ! options.append && cfg.initialPost && ! state.post ) {
					var initial = state.posts.find( function ( p ) {
						return p.id === cfg.initialPost;
					} );
					if ( initial ) {
						openPost( initial );
					} else {
						// Absent de la page de liste chargée (pagination, recherche) :
						// on le demande directement.
						apiFetch( { path: '/leiho/v1/posts/' + cfg.initialPost } )
							.then( openPost )
							.catch( function () {
								toast( __( 'This content no longer exists or you’re not allowed to edit it.', 'leiho' ), true );
							} );
					}
				}
			} )
			.catch( function ( err ) {
				toast( ( err && err.message ) || __( 'Couldn’t load the content list.', 'leiho' ), true );
			} );
	}

	// Onglet Pages : arborescence par dossier (segments du chemin sur le front),
	// avec recherche serveur. Comme un explorateur de fichiers.
	function postPath( post ) {
		try {
			return new URL( post.preview_url || post.front_url ).pathname;
		} catch ( e ) {
			return '/' + ( post.title || '' );
		}
	}

	function renderPagesTab() {
		els.pagesList.innerHTML = '';

		var searchId = uid( 'search' );
		var searchLabel = document.createElement( 'label' );
		searchLabel.className = 'screen-reader-text';
		searchLabel.setAttribute( 'for', searchId );
		searchLabel.textContent = __( 'Search pages', 'leiho' );
		els.pagesList.appendChild( searchLabel );

		var search = document.createElement( 'input' );
		search.type = 'search';
		search.id = searchId;
		search.className = 'leiho-pages-search';
		search.placeholder = __( 'Search pages…', 'leiho' );
		search.value = state.postsSearch;
		els.pagesList.appendChild( search );

		var treeWrap = document.createElement( 'div' );
		treeWrap.setAttribute( 'role', 'tree' );
		treeWrap.setAttribute( 'aria-label', __( 'Editable content', 'leiho' ) );
		els.pagesList.appendChild( treeWrap );

		if ( state.postsPage < state.postsTotalPages ) {
			var more = document.createElement( 'button' );
			more.type = 'button';
			more.className = 'leiho-btn leiho-btn--quiet leiho-pages-more';
			more.textContent = __( 'Load more content', 'leiho' );
			more.addEventListener( 'click', function () {
				more.disabled = true;
				loadPosts( { append: true } );
			} );
			els.pagesList.appendChild( more );
		}

		els.pagesList.appendChild( renderCreateBox() );

		buildTree( treeWrap );

		search.addEventListener(
			'input',
			debounce( function () {
				state.postsSearch = search.value.trim();
				loadPosts().then( function () {
					var next = els.pagesList.querySelector( '.leiho-pages-search' );
					if ( next ) {
						next.focus();
						next.setSelectionRange( next.value.length, next.value.length );
					}
				} );
			}, 300 )
		);
	}

	function buildTree( treeWrap ) {
		treeWrap.innerHTML = '';
		var root = { folders: {}, pages: [] };

		state.posts.forEach( function ( post ) {
			var segments = postPath( post ).split( '/' ).filter( Boolean );
			var node = root;
			segments.slice( 0, -1 ).forEach( function ( seg ) {
				if ( ! node.folders[ seg ] ) {
					node.folders[ seg ] = { folders: {}, pages: [] };
				}
				node = node.folders[ seg ];
			} );
			node.pages.push( post );
		} );

		renderLevel( root, treeWrap, 0, !! state.postsSearch );
		markActivePage();
	}

	function renderLevel( node, parent, depth, expandAll ) {
		Object.keys( node.folders ).sort().forEach( function ( name ) {
			var folder = node.folders[ name ];

			var row = document.createElement( 'button' );
			row.type = 'button';
			row.className = 'leiho-tree-folder';
			row.style.paddingInlineStart = 8 + depth * 14 + 'px';
			row.setAttribute( 'aria-expanded', expandAll ? 'true' : 'false' );

			var chevron = icon( 'chevron', 13 );
			chevron.classList.add( 'leiho-tree-chevron' );
			row.appendChild( chevron );

			row.appendChild( icon( 'folder', 14 ) );

			var text = document.createElement( 'span' );
			text.className = 'leiho-tree-label';
			text.textContent = name;
			row.appendChild( text );

			parent.appendChild( row );

			var children = document.createElement( 'div' );
			children.setAttribute( 'role', 'group' );
			children.hidden = ! expandAll;
			chevron.classList.toggle( 'open', expandAll );
			parent.appendChild( children );

			row.addEventListener( 'click', function () {
				children.hidden = ! children.hidden;
				chevron.classList.toggle( 'open', ! children.hidden );
				row.setAttribute( 'aria-expanded', children.hidden ? 'false' : 'true' );
			} );

			renderLevel( folder, children, depth + 1, expandAll );
		} );

		node.pages
			.slice()
			.sort( function ( a, b ) {
				return postPath( a ).localeCompare( postPath( b ) );
			} )
			.forEach( function ( post ) {
				parent.appendChild( renderPageItem( post, depth ) );
			} );
	}

	function renderPageItem( post, depth ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'leiho-page-row';
		wrap.setAttribute( 'role', 'treeitem' );
		wrap.setAttribute( 'aria-selected', state.post && state.post.id === post.id ? 'true' : 'false' );

		var item = document.createElement( 'button' );
		item.type = 'button';
		item.className = 'leiho-page-item';
		item.dataset.id = post.id;
		item.style.paddingInlineStart = 8 + depth * 14 + 18 + 'px';
		item.title = postPath( post );

		item.appendChild( icon( 'page', 13 ) );

		var name = document.createElement( 'span' );
		name.className = 'leiho-page-item-title';
		name.textContent = post.title || __( '(no title)', 'leiho' );
		item.appendChild( name );

		if ( 'publish' !== post.status ) {
			var status = document.createElement( 'span' );
			status.className = 'leiho-page-item-status';
			status.textContent = post.status;
			item.appendChild( status );
		}

		item.addEventListener( 'click', function () {
			if ( state.post && state.post.id === post.id ) {
				return;
			}
			if ( ! confirmLoseChanges() ) {
				return;
			}
			openPost( post );
		} );

		wrap.appendChild( item );
		wrap.appendChild( renderPageActions( post ) );
		return wrap;
	}

	/** Dupliquer / supprimer, sans passer par wp-admin. */
	function renderPageActions( post ) {
		var actions = document.createElement( 'span' );
		actions.className = 'leiho-page-actions';

		var duplicate = document.createElement( 'button' );
		duplicate.type = 'button';
		duplicate.className = 'leiho-page-action';
		duplicate.textContent = '⧉';
		/* translators: %s: content title. */
		duplicate.title = sprintf( __( 'Duplicate “%s”', 'leiho' ), post.title || '' );
		duplicate.setAttribute(
			'aria-label',
			post.title
				? /* translators: %s: content title. */
				  sprintf( __( 'Duplicate %s', 'leiho' ), post.title )
				: __( 'Duplicate this content', 'leiho' )
		);
		duplicate.addEventListener( 'click', function ( event ) {
			event.stopPropagation();
			duplicate.disabled = true;
			apiFetch( { path: '/leiho/v1/posts/' + post.id + '/duplicate', method: 'POST' } )
				.then( function ( copy ) {
					/* translators: %s: content title. */
					toast( sprintf( __( '“%s” created as a draft.', 'leiho' ), copy.title ) );
					return loadPosts();
				} )
				.catch( function ( err ) {
					toast( ( err && err.message ) || __( 'Couldn’t duplicate this content.', 'leiho' ), true );
				} )
				.finally( function () {
					duplicate.disabled = false;
				} );
		} );
		actions.appendChild( duplicate );

		if ( post.can_delete ) {
			var remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'leiho-page-action leiho-page-action-danger';
			remove.textContent = '×';
			/* translators: %s: content title. */
			remove.title = sprintf( __( 'Move “%s” to trash', 'leiho' ), post.title || '' );
			remove.setAttribute(
				'aria-label',
				post.title
					? /* translators: %s: content title. */
					  sprintf( __( 'Move %s to trash', 'leiho' ), post.title )
					: __( 'Move this content to trash', 'leiho' )
			);
			remove.addEventListener( 'click', function ( event ) {
				event.stopPropagation();
				/* translators: %s: content title. */
				if ( ! window.confirm( sprintf( __( 'Move “%s” to trash?', 'leiho' ), post.title || '' ) ) ) {
					return;
				}
				apiFetch( { path: '/leiho/v1/posts/' + post.id, method: 'DELETE' } )
					.then( function () {
						toast( __( 'Content moved to trash.', 'leiho' ) );
						if ( state.post && state.post.id === post.id ) {
							closePost();
						}
						return loadPosts();
					} )
					.catch( function ( err ) {
						toast( ( err && err.message ) || __( 'Couldn’t move this content to trash.', 'leiho' ), true );
					} );
			} );
			actions.appendChild( remove );
		}

		return actions;
	}

	/** Création d'un contenu depuis l'éditeur. */
	function renderCreateBox() {
		var box = document.createElement( 'div' );
		box.className = 'leiho-pages-create';

		var types = ( cfg.postTypes || [] ).filter( function ( t ) {
			return t.canCreate;
		} );
		if ( ! types.length ) {
			return box;
		}

		var toggle = document.createElement( 'button' );
		toggle.type = 'button';
		toggle.className = 'leiho-btn leiho-btn--quiet leiho-create-toggle';
		toggle.textContent = __( '+ New content', 'leiho' );
		toggle.setAttribute( 'aria-expanded', 'false' );
		box.appendChild( toggle );

		var form = document.createElement( 'form' );
		form.className = 'leiho-create-form';
		form.hidden = true;

		var titleId = uid( 'new-title' );
		var typeId = uid( 'new-type' );

		var titleLabel = document.createElement( 'label' );
		titleLabel.setAttribute( 'for', titleId );
		titleLabel.textContent = __( 'Title', 'leiho' );
		form.appendChild( titleLabel );

		var title = document.createElement( 'input' );
		title.type = 'text';
		title.id = titleId;
		title.required = true;
		form.appendChild( title );

		var typeLabel = document.createElement( 'label' );
		typeLabel.setAttribute( 'for', typeId );
		typeLabel.textContent = __( 'Type', 'leiho' );
		form.appendChild( typeLabel );

		var type = document.createElement( 'select' );
		type.id = typeId;
		types.forEach( function ( t ) {
			var opt = document.createElement( 'option' );
			opt.value = t.name;
			opt.textContent = t.label;
			type.appendChild( opt );
		} );
		form.appendChild( type );

		var submit = document.createElement( 'button' );
		submit.type = 'submit';
		submit.className = 'leiho-btn';
		submit.textContent = __( 'Create as draft', 'leiho' );
		form.appendChild( submit );

		toggle.addEventListener( 'click', function () {
			form.hidden = ! form.hidden;
			toggle.setAttribute( 'aria-expanded', form.hidden ? 'false' : 'true' );
			if ( ! form.hidden ) {
				title.focus();
			}
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( ! title.value.trim() ) {
				return;
			}
			submit.disabled = true;
			apiFetch( {
				path: '/leiho/v1/posts',
				method: 'POST',
				data: { title: title.value.trim(), post_type: type.value },
			} )
				.then( function ( post ) {
					title.value = '';
					form.hidden = true;
					toggle.setAttribute( 'aria-expanded', 'false' );
					/* translators: %s: content title. */
					toast( sprintf( __( '“%s” created as a draft.', 'leiho' ), post.title ) );
					return loadPosts().then( function () {
						var fresh = state.posts.find( function ( p ) {
							return p.id === post.id;
						} );
						if ( fresh && confirmLoseChanges() ) {
							openPost( fresh );
						}
					} );
				} )
				.catch( function ( err ) {
					toast( ( err && err.message ) || __( 'Couldn’t create this content.', 'leiho' ), true );
				} )
				.finally( function () {
					submit.disabled = false;
				} );
		} );

		box.appendChild( form );
		return box;
	}

	function markActivePage() {
		els.pagesList.querySelectorAll( '.leiho-page-item' ).forEach( function ( item ) {
			var active = !! state.post && Number( item.dataset.id ) === state.post.id;
			item.classList.toggle( 'active', active );
			if ( item.parentElement ) {
				item.parentElement.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			}
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Ouverture d'une page
	 * ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------ *
	 * Statut du contenu (brouillon, publié…) : changé sans quitter Leiho
	 * ------------------------------------------------------------------ */

	var STATUS_LABELS = {
		publish: __( 'Published', 'leiho' ),
		draft: __( 'Draft', 'leiho' ),
		pending: __( 'Pending review', 'leiho' ),
		private: __( 'Private', 'leiho' ),
		future: __( 'Scheduled', 'leiho' ),
	};

	// Point de couleur de chaque statut dans le menu (LeihoUI.select).
	var STATUS_DOTS = { publish: 'ok', future: 'accent', draft: 'warn', pending: 'pending', private: 'purple' };

	function renderStatus() {
		var select = els.status;
		if ( ! select ) {
			return;
		}
		select.hidden = ! state.post;
		if ( ! state.post ) {
			return;
		}
		var type = ( cfg.postTypes || [] ).find( function ( t ) {
			return t.name === state.post.type;
		} );
		var canPublish = ! type || false !== type.canPublish;
		var current = state.post.status;
		var options = canPublish ? [ 'draft', 'pending', 'publish', 'private' ] : [ 'draft', 'pending' ];
		if ( options.indexOf( current ) === -1 ) {
			options.unshift( current ); // Statut actuel (programmé…) toujours affiché.
		}
		select.innerHTML = '';
		options.forEach( function ( status ) {
			var opt = document.createElement( 'option' );
			opt.value = status;
			opt.textContent = STATUS_LABELS[ status ] || status;
			opt.dataset.dot = STATUS_DOTS[ status ] || 'neutral';
			opt.selected = status === current;
			select.appendChild( opt );
		} );
		select.dataset.status = current;
	}

	if ( els.status ) {
		els.status.addEventListener( 'change', function () {
			if ( ! state.post ) {
				return;
			}
			var post = state.post;
			var wanted = els.status.value;
			els.status.disabled = true;
			apiFetch( { path: '/leiho/v1/posts/' + post.id + '/status', method: 'POST', data: { status: wanted } } )
				.then( function ( fresh ) {
					post.status = fresh.status;
					/* translators: %s: content status (e.g. Published). */
					toast( sprintf( __( 'Status: %s.', 'leiho' ), STATUS_LABELS[ fresh.status ] || fresh.status ) );
					renderEntryLinks();
					emitChanged( post );
				} )
				.catch( function ( err ) {
					toast( ( err && err.message ) || __( 'Couldn’t change the status.', 'leiho' ), true );
				} )
				.finally( function () {
					els.status.disabled = false;
					renderStatus();
				} );
		} );
	}

	function closePost() {
		state.post = null;
		state.schemas = {};
		state.fields = {};
		state.dirtyByPost = {};
		state.fieldErrors = {};
		state.structuralDirty = {};
		state.structureStale = false;
		state.sections = [];
		state.selection = 'page';
		els.title.textContent = '';
		renderStatus();
		renderEntryLinks();
		els.tabStructure.disabled = true;
		els.frame.hidden = true;
		els.framePlaceholder.hidden = false;
		renderInspector();
		renderStructure();
		setButtons();
		switchTab( 'pages' );
	}

	/** URL de l'entrée dans la vue Collections. */
	function collectionsUrl( post ) {
		return cfg.collectionsUrl + '&type=' + encodeURIComponent( post.type ) + '&id=' + post.id;
	}

	function isFormType( type ) {
		return ( cfg.formTypes || [] ).indexOf( type ) !== -1;
	}

	/**
	 * Collections : « Éditeur visuel » (entrée avec une page sur le site) et
	 * « Voir sur le site » (entrée publiée).
	 */
	function renderEntryLinks() {
		if ( FORM && els.root ) {
			els.root.classList.toggle( 'has-entry', !! state.post );
		}
		if ( els.historyToggle ) {
			els.historyToggle.disabled = ! state.post;
			if ( ! state.post ) {
				toggleHistory( false );
			}
		}
		var post = state.post;
		var pages = !! post && ! isFormType( post.type );
		if ( els.openVisual ) {
			var visual = pages && !! post.preview_url && !! cfg.frontOrigin && !! cfg.editorUrl;
			els.openVisual.hidden = ! visual;
			if ( visual ) {
				els.openVisual.href = cfg.editorUrl + '&post=' + post.id;
				/* translators: %s: content title. */
				els.openVisual.title = sprintf( __( 'Open “%s” in the visual editor', 'leiho' ), post.title || '' );
			}
		}
		if ( els.openSite ) {
			var live = pages && !! post.front_url && 'publish' === post.status;
			els.openSite.hidden = ! live;
			if ( live ) {
				els.openSite.href = post.front_url;
			}
		}
	}

	/** Collections : l'historique de l'entrée, à droite des champs. */
	function toggleHistory( open ) {
		if ( ! FORM || ! els.historyToggle ) {
			return;
		}
		els.root.classList.toggle( 'is-history-open', open );
		els.historyToggle.setAttribute( 'aria-pressed', open ? 'true' : 'false' );
		if ( open ) {
			switchTab( 'history' );
		}
	}

	/** Prévient la vue Collections (liste des entrées) d'un changement. */
	function emitChanged( post ) {
		if ( ! FORM || ! post ) {
			return;
		}
		document.dispatchEvent( new CustomEvent( 'leiho:entry-changed', { detail: { id: post.id, type: post.type, status: post.status } } ) );
	}

	/* ------------------------------------------------------------------ *
	 * Langues
	 * ------------------------------------------------------------------ */

	var LOCALE_STATUS = {
		missing: __( 'not translated', 'leiho' ),
		partial: __( 'partly translated', 'leiho' ),
		outdated: __( 'original changed', 'leiho' ),
	};
	var LOCALE_DOTS = { complete: 'ok', partial: 'warn', outdated: 'warn', missing: 'neutral' };

	/** Sélecteur de langue : seulement pour une entrée de Collections traduisible. */
	function renderLocale( info ) {
		var select = els.locale;
		if ( ! select ) {
			return;
		}
		var translation = !! info && info.locale !== info.default;
		select.hidden = ! info;
		els.root.classList.toggle( 'is-translation', translation );
		if ( els.translate ) {
			els.translate.hidden = ! translation || ! window.LeihoAI || ! window.LeihoAI.enabled();
		}
		if ( ! info ) {
			return;
		}
		select.innerHTML = '';
		info.locales.forEach( function ( locale ) {
			var status = ( info.statuses || {} )[ locale.code ] || 'complete';
			var opt = document.createElement( 'option' );
			opt.value = locale.code;
			opt.textContent = LOCALE_STATUS[ status ]
				? /* translators: 1: language name, 2: translation status. */ sprintf( __( '%1$s · %2$s', 'leiho' ), locale.label, LOCALE_STATUS[ status ] )
				: locale.label;
			opt.dataset.dot = LOCALE_DOTS[ status ] || 'neutral';
			opt.selected = locale.code === info.locale;
			select.appendChild( opt );
		} );
		select.dataset.status = ( info.statuses || {} )[ info.locale ] || 'complete';
	}

	/** Change la langue éditée et rouvre l'entrée courante dans cette langue. */
	function switchLocale( code ) {
		if ( ! state.post || ! I18N ) {
			return;
		}
		var wanted = code === I18N.default ? '' : code;
		if ( wanted === state.locale ) {
			return;
		}
		if ( ! confirmLoseChanges() ) {
			renderLocale( ( state.schemas[ String( state.post.id ) ] || {} ).i18n );
			return;
		}
		state.locale = wanted;
		var id = state.post.id;
		apiFetch( { path: '/leiho/v1/posts/' + id } )
			.then( function ( fresh ) {
				openPost( fresh );
				if ( ! FORM ) {
					loadPosts(); // Titres et adresses de la liste dans cette langue.
				}
			} )
			.catch( function ( err ) {
				toast( ( err && err.message ) || __( 'Couldn’t switch language.', 'leiho' ), true );
			} );
	}

	if ( els.locale ) {
		els.locale.addEventListener( 'change', function () {
			switchLocale( els.locale.value );
		} );
	}

	/**
	 * Traductions proposées par un agent sur une entrée en ligne : elles
	 * arrivent comme une saisie, à relire puis enregistrer (ou annuler).
	 * Rien n'est en ligne avant.
	 */
	function applySuggestions( post, schema ) {
		var pending = schema && schema.i18n && schema.i18n.pending ? schema.i18n.pending : {};
		var count = 0;
		Object.keys( pending ).forEach( function ( path ) {
			var field = state.fields[ fieldKey( post.id, path ) ];
			if ( field ) {
				rootCtx( field ).write( clone( pending[ path ] ) );
				count++;
			}
		} );
		if ( count ) {
			toast(
				sprintf(
					/* translators: %d: number of suggested translations. */
					_n( '%d translation suggested by an agent. Review it, then save.', '%d translations suggested by an agent. Review them, then save.', count, 'leiho' ),
					count
				),
				false
			);
		}
	}

	/**
	 * Traduction par l'IA des champs pas encore traduits : les textes
	 * arrivent comme une saisie (aperçu, annuler), à relire puis enregistrer.
	 */
	function translateWithAI() {
		var post = state.post;
		if ( ! post || ! state.locale || state.saving ) {
			return;
		}
		if ( isDirty() ) {
			// L'IA part de la traduction enregistrée : rien de la saisie en cours n'est perdu.
			toast( __( 'Save your changes first, then translate.', 'leiho' ), true );
			return;
		}
		els.translate.disabled = true;
		els.translate.classList.add( 'is-busy' );
		apiFetch( { path: '/leiho/v1/ai/translate', method: 'POST', data: { post_id: post.id, locale: state.locale, mode: 'missing' } } )
			.then( function ( result ) {
				if ( state.post !== post ) {
					return;
				}
				var count = 0;
				Object.keys( result.values || {} ).forEach( function ( path ) {
					var field = state.fields[ fieldKey( post.id, path ) ];
					if ( field ) {
						rootCtx( field ).write( clone( result.values[ path ] ) );
					}
				} );
				count = ( result.items || [] ).length;
				renderInspector();
				var warnings = Object.keys( result.warnings || {} ).length;
				var message = sprintf(
					/* translators: %d: number of translated texts. */
					_n( '%d text translated. Review it, then save.', '%d texts translated. Review them, then save.', count, 'leiho' ),
					count
				);
				if ( warnings ) {
					/* translators: %d: number of texts to check. */
					message += ' ' + sprintf( _n( '%d needs a check (length or forbidden words).', '%d need a check (length or forbidden words).', warnings, 'leiho' ), warnings );
				}
				if ( result.remaining ) {
					message += ' ' + __( 'Save, then translate again for the rest.', 'leiho' );
				}
				toast( message, false );
			} )
			.catch( function ( err ) {
				toast( ( err && err.message ) || __( 'Couldn’t translate this entry.', 'leiho' ), true );
			} )
			.then( function () {
				els.translate.disabled = false;
				els.translate.classList.remove( 'is-busy' );
			} );
	}

	if ( els.translate ) {
		els.translate.addEventListener( 'click', translateWithAI );
	}

	function openPost( post, options ) {
		options = options || {};
		// Contenu sans page sur le site (collection sans chemin) : sa collection.
		if ( ! FORM && cfg.collectionsUrl && isFormType( post.type ) ) {
			if ( confirmLoseChanges() ) {
				window.location.href = collectionsUrl( post );
			}
			return;
		}
		if ( ! FORM && ! post.preview_url ) {
			toast( __( 'This content has no mapped URL. Check the Leiho settings.', 'leiho' ), true );
			return;
		}

		state.post = post;
		state.schemas = {};
		state.fields = {};
		state.dirtyByPost = {};
		state.structuralDirty = {};
		state.structureStale = false;
		state.sections = [];
		state.selection = 'page';

		els.title.textContent = post.title || '';
		renderStatus();
		renderEntryLinks();
		els.tabStructure.disabled = false;
		if ( els.tabHistory ) {
			els.tabHistory.disabled = false;
		}
		markActivePage();
		setButtons();

		return apiFetch( { path: '/leiho/v1/schema/' + post.id } ).then( function ( schema ) {
			indexSchema( schema );
			renderLocale( schema.i18n );

			var draft = readDraft( post.id );
			if ( draft && draft.revision === schema.revision && draft.dirty ) {
				var when = new Date( draft.savedAt );
				/* translators: %s: date and time the unsaved changes were made. */
				if ( window.confirm( sprintf( __( 'Unsaved changes from %s were found. Restore them?', 'leiho' ), when.toLocaleString( LOCALE ) ) ) ) {
					applyDraft( draft );
				} else {
					clearDraft( post.id );
				}
			} else if ( draft ) {
				clearDraft( post.id );
			}

			if ( state.post !== post ) {
				return; // Une autre entrée a été ouverte entre-temps.
			}
			resetHistory();
			applySuggestions( post, schema );
			renderStructure();
			renderInspector();
			if ( FORM ) {
				document.title = ( post.title || __( 'Edit entry', 'leiho' ) ) + ' ‹ Leiho';
				if ( els.historyList && ! els.historyList.hidden ) {
					renderHistory();
				}
				if ( state.pendingField ) {
					var target = state.pendingField;
					state.pendingField = '';
					focusPanelField( fieldKey( post.id, target ), fieldKey( post.id, target.split( '.' )[ 0 ] ) );
				}
				setButtons();
				return;
			}
			// Le schéma donne l'adresse dans la langue éditée (/fr/…), et la page
			// modèle d'un contenu qui n'est pas encore sur le site (sauf si
			// l'iframe est déjà sur sa page : navigation dans le site).
			state.standIn = options.keepFrame ? null : schema.stand_in || null;
			state.previewUrl = schema.preview_url || post.preview_url;
			if ( options.keepFrame ) {
				renderStandInBar( '' );
				// L'iframe est déjà sur la bonne page (navigation client du site) :
				// on rejoue son handshake au lieu de la recharger.
				if ( options.ready ) {
					onBridgeReady( options.ready );
				} else {
					hydrateFrame();
				}
			} else {
				loadFrame( postFrameUrl() );
			}
			switchTab( 'structure' );
			setButtons();
		} );
	}

	/** Adresse de l'aperçu du contenu ouvert : la sienne, ou sa page modèle. */
	function postFrameUrl() {
		if ( state.standIn && state.standIn.preview_url ) {
			return state.standIn.preview_url;
		}
		return state.previewUrl || ( state.post && state.post.preview_url ) || '';
	}

	function loadFrame( url ) {
		state.bridgeReady = false;
		state.knownFields = {};
		state.adoptSent = false;
		els.framePlaceholder.hidden = true;
		els.frameHelp.hidden = true;
		els.frame.hidden = false;

		var sep = url.indexOf( '?' ) === -1 ? '?' : '&';
		state.frameUrl = url;
		var token = ++state.frameToken;
		clearInterval( state.pingTimer );
		// Le bridge s'annonce une fois en démarrant ; si cette annonce se perd
		// (script du site chargé avant ou pendant que l'iframe change de page),
		// on la lui redemande une fois la page chargée, jusqu'à sa réponse.
		els.frame.onload = function () {
			if ( token !== state.frameToken || state.bridgeReady ) {
				return;
			}
			var tries = 0;
			clearInterval( state.pingTimer );
			state.pingTimer = setInterval( function () {
				if ( token !== state.frameToken || state.bridgeReady || ++tries > 8 ) {
					clearInterval( state.pingTimer );
					return;
				}
				postToFrame( { type: 'ping' } );
			}, 750 );
		};
		els.frame.src = url + sep + 'leiho=' + Date.now();
		renderStandInBar( url );

		clearTimeout( state.handshakeTimer );
		state.handshakeTimer = setTimeout( function () {
			if ( ! state.bridgeReady ) {
				els.frameHelp.hidden = false;
			}
		}, cfg.handshakeTimeout || 8000 );
	}

	/** Bandeau « Aperçu du brouillon » quand l'iframe montre la page modèle. */
	function renderStandInBar( url ) {
		var show = !! ( state.standIn && state.standIn.preview_url === url );
		if ( ! els.standInBar ) {
			if ( ! show || ! els.frameWrap ) {
				return;
			}
			els.standInBar = document.createElement( 'div' );
			els.standInBar.className = 'leiho-standin-bar';
			els.standInBar.setAttribute( 'role', 'status' );
			els.frameWrap.insertBefore( els.standInBar, els.frameWrap.firstChild );
		}
		els.standInBar.hidden = ! show;
		if ( show ) {
			els.standInBar.textContent = sprintf(
				/* translators: %s: title of the published entry whose page shows the draft. */
				__( 'Draft preview: this content isn’t on the site yet, so it is shown in the page of “%s”. What doesn’t come from this content (date, lists…) is that page’s.', 'leiho' ),
				state.standIn.title
			);
		}
	}

	/* ------------------------------------------------------------------ *
	 * Structure (arbre des sections) + opérations structurelles
	 * ------------------------------------------------------------------ */

	/**
	 * Résout un chemin pointé vers son conteneur : { topField, def, value, meta }.
	 * Rend null si le chemin ne correspond à rien de chargé.
	 */
	function resolvePath( postId, path ) {
		var parts = path.split( '.' );
		var top = state.fields[ fieldKey( postId, parts[ 0 ] ) ];
		if ( ! top ) {
			return null;
		}

		var def = top;
		var value = top.value;
		var meta = top.meta;

		for ( var i = 1; i < parts.length; i++ ) {
			var seg = parts[ i ];
			if ( ( 'repeater' === def.type || 'flexible_content' === def.type ) && ! isNaN( Number( seg ) ) ) {
				var index = Number( seg );
				var row = ( value || [] )[ index ];
				if ( ! row ) {
					return null;
				}
				var subs = rowSubs( def, row );
				var next = parts[ ++i ];
				var sub = subs.find( function ( s ) {
					return s.path === next;
				} );
				if ( ! sub ) {
					return null;
				}
				meta = ( ( meta || [] )[ index ] || {} )[ next ];
				value = row[ next ];
				def = sub;
				continue;
			}

			var owned = ( def.sub_fields || [] ).find( function ( s ) {
				return s.path === seg;
			} );
			if ( ! owned ) {
				return null;
			}
			meta = ( meta || {} )[ seg ];
			value = ( value || {} )[ seg ];
			def = owned;
		}

		return { topField: top, def: def, value: value, meta: meta };
	}

	/** Champs flexible content présents sur la page, via les sections annoncées. */
	function layoutHosts() {
		var hosts = [];
		state.sections.forEach( function ( section ) {
			if ( ! section.layout || ! section.layout.post || ! section.layout.path ) {
				return;
			}
			var key = section.layout.post + ':' + section.layout.path;
			if ( hosts.some( function ( h ) {
				return h.key === key;
			} ) ) {
				return;
			}
			var resolved = resolvePath( section.layout.post, section.layout.path );
			if ( resolved && 'flexible_content' === resolved.def.type ) {
				hosts.push( {
					key: key,
					post: section.layout.post,
					path: section.layout.path,
					resolved: resolved,
				} );
			}
		} );
		return hosts;
	}

	function commitStructure( host ) {
		var top = host.resolved.topField;
		markDirty( top._post, top.path, top.value );
		state.structuralDirty[ fieldKey( top._post, top.path ) ] = true;
		state.structureStale = true;
		pushHistory();
		renderStructure();
		renderInspector();
		setButtons();
	}

	function emptyRowFor( subs ) {
		var row = {};
		( subs || [] ).forEach( function ( sub ) {
			if ( 'repeater' === sub.type || 'flexible_content' === sub.type ) {
				row[ sub.path ] = [];
			} else if ( 'group' === sub.type || 'clone' === sub.type ) {
				row[ sub.path ] = emptyRowFor( sub.sub_fields );
			} else if ( 'true_false' === sub.type ) {
				row[ sub.path ] = false;
			} else if ( 'gallery' === sub.type || 'relationship' === sub.type || 'taxonomy' === sub.type ) {
				row[ sub.path ] = [];
			} else if ( 'link' === sub.type ) {
				row[ sub.path ] = { url: '', title: '', target: '' };
			} else {
				row[ sub.path ] = '';
			}
		} );
		return row;
	}

	function moveRow( host, index, dir ) {
		var rows = host.resolved.value;
		var meta = host.resolved.meta || [];
		var target = index + dir;
		if ( target < 0 || target >= rows.length ) {
			return;
		}
		var tmp = rows[ index ];
		rows[ index ] = rows[ target ];
		rows[ target ] = tmp;
		var tm = meta[ index ];
		meta[ index ] = meta[ target ];
		meta[ target ] = tm;
		commitStructure( host );
	}

	function duplicateRow( host, index ) {
		var rows = host.resolved.value;
		var meta = host.resolved.meta || [];
		rows.splice( index + 1, 0, clone( rows[ index ] ) );
		meta.splice( index + 1, 0, clone( meta[ index ] || {} ) );
		commitStructure( host );
	}

	function deleteRow( host, index, label ) {
		/* translators: %s: section name. */
		if ( ! window.confirm( sprintf( __( 'Delete the “%s” section?', 'leiho' ), label ) ) ) {
			return;
		}
		host.resolved.value.splice( index, 1 );
		( host.resolved.meta || [] ).splice( index, 1 );
		commitStructure( host );
	}

	function addRow( host, layoutName, atIndex ) {
		var layout = ( host.resolved.def.layouts || [] ).find( function ( l ) {
			return l.name === layoutName;
		} );
		if ( ! layout ) {
			return;
		}
		var row = emptyRowFor( layout.sub_fields );
		row._layout = layout.name;
		var index = undefined === atIndex ? host.resolved.value.length : atIndex;
		host.resolved.value.splice( index, 0, row );
		( host.resolved.meta || [] ).splice( index, 0, {} );
		commitStructure( host );
		/* translators: %s: section type name. */
		announceToScreenReader( sprintf( __( '“%s” section added.', 'leiho' ), layout.label ) );
	}

	function treeNode( id, iconName, label, count, options ) {
		options = options || {};
		var row = document.createElement( 'div' );
		row.className = 'leiho-tree-row';
		row.setAttribute( 'role', 'treeitem' );
		row.setAttribute( 'aria-selected', state.selection === id ? 'true' : 'false' );

		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'leiho-tree-node' + ( state.selection === id ? ' active' : '' );
		btn.dataset.node = id;

		btn.appendChild( icon( iconName ) );

		var text = document.createElement( 'span' );
		text.className = 'leiho-tree-label';
		text.textContent = label;
		btn.appendChild( text );

		if ( count ) {
			var badge = document.createElement( 'span' );
			badge.className = 'leiho-tree-count';
			badge.textContent = count;
			/* translators: %d: number of editable fields. */
			badge.title = sprintf( _n( '%d editable field', '%d editable fields', count, 'leiho' ), count );
			btn.appendChild( badge );
		}

		btn.addEventListener( 'click', function () {
			selectNode( id );
		} );
		row.appendChild( btn );

		if ( options.actions ) {
			row.appendChild( options.actions );
		}

		return row;
	}

	function rowActions( host, index, label ) {
		var wrap = document.createElement( 'span' );
		wrap.className = 'leiho-tree-actions';

		[
			{
				label: '↑',
				title: __( 'Move section up', 'leiho' ),
				disabled: 0 === index,
				run: function () {
					moveRow( host, index, -1 );
				},
			},
			{
				label: '↓',
				title: __( 'Move section down', 'leiho' ),
				disabled: index === host.resolved.value.length - 1,
				run: function () {
					moveRow( host, index, 1 );
				},
			},
			{
				label: '⧉',
				title: __( 'Duplicate section', 'leiho' ),
				disabled: false,
				run: function () {
					duplicateRow( host, index );
				},
			},
			{
				label: '×',
				title: __( 'Delete section', 'leiho' ),
				disabled: false,
				run: function () {
					deleteRow( host, index, label );
				},
			},
		].forEach( function ( action ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'leiho-tree-action';
			btn.textContent = action.label;
			btn.title = action.title;
			/* translators: 1: action (e.g. “Move section up”), 2: section name. */
			btn.setAttribute( 'aria-label', sprintf( __( '%1$s: %2$s', 'leiho' ), action.title, label ) );
			btn.disabled = action.disabled;
			btn.addEventListener( 'click', function ( event ) {
				event.stopPropagation();
				action.run();
			} );
			wrap.appendChild( btn );
		} );

		return wrap;
	}

	function addSectionBox( hosts ) {
		var box = document.createElement( 'div' );
		box.className = 'leiho-add-section';

		hosts.forEach( function ( host ) {
			var layouts = host.resolved.def.layouts || [];
			if ( ! layouts.length ) {
				return;
			}

			var selectId = uid( 'layout' );
			var label = document.createElement( 'label' );
			label.setAttribute( 'for', selectId );
			/* translators: %s: name of the flexible content field. */
			label.textContent = sprintf( __( 'Add a section (%s)', 'leiho' ), host.resolved.def.label );
			box.appendChild( label );

			var picker = document.createElement( 'div' );
			picker.className = 'leiho-add-section-row';

			var select = document.createElement( 'select' );
			select.id = selectId;
			layouts.forEach( function ( layout ) {
				var opt = document.createElement( 'option' );
				opt.value = layout.name;
				opt.textContent = layout.label;
				select.appendChild( opt );
			} );
			picker.appendChild( select );

			var add = document.createElement( 'button' );
			add.type = 'button';
			add.className = 'leiho-btn';
			add.textContent = __( 'Add', 'leiho' );
			add.addEventListener( 'click', function () {
				addRow( host, select.value );
			} );
			picker.appendChild( add );

			box.appendChild( picker );
		} );

		return box;
	}

	function renderStructure() {
		els.structureTree.innerHTML = '';
		if ( ! state.post ) {
			return;
		}

		var tree = document.createElement( 'div' );
		tree.setAttribute( 'role', 'tree' );
		tree.setAttribute( 'aria-label', __( 'Page sections', 'leiho' ) );
		els.structureTree.appendChild( tree );

		tree.appendChild( treeNode( 'page', 'page', state.post.title || __( 'Page', 'leiho' ), 0 ) );

		var hosts = layoutHosts();

		if ( state.structureStale && hosts.length ) {
			// Après une opération structurelle, les sections annoncées par le
			// bridge ne correspondent plus au contenu : on rend l'arbre depuis
			// les lignes du flexible content, source de vérité en attendant le save.
			hosts.forEach( function ( host ) {
				( host.resolved.value || [] ).forEach( function ( row, index ) {
					var layout = layoutOf( host.resolved.def, row );
					var label = layout ? layout.label : row._layout;
					tree.appendChild(
						treeNode( 'row:' + host.key + ':' + index, 'section', label, 0, {
							actions: rowActions( host, index, label ),
						} )
					);
				} );
			} );

			var notice = document.createElement( 'p' );
			notice.className = 'leiho-tree-hint';
			notice.textContent = __( 'Structure changed: save to see it in the preview.', 'leiho' );
			els.structureTree.appendChild( notice );
		} else {
			state.sections.forEach( function ( section ) {
				var editable = ( section.fields || [] ).length;
				var host = null;
				if ( section.layout ) {
					host = hosts.find( function ( h ) {
						return h.key === section.layout.post + ':' + section.layout.path;
					} );
				}
				tree.appendChild(
					treeNode( section.id, 'section', section.label, editable, {
						actions: host ? rowActions( host, section.layout.index, section.label ) : null,
					} )
				);
			} );
		}

		if ( hosts.length ) {
			els.structureTree.appendChild( addSectionBox( hosts ) );
		}

		if ( ! state.sections.length && ! state.structureStale ) {
			var hint = document.createElement( 'p' );
			hint.className = 'leiho-tree-hint';
			if ( ! state.bridgeReady ) {
				hint.textContent = __( 'The structure will appear once the preview responds.', 'leiho' );
			} else if ( state.bridgeVersion < 3 ) {
				hint.textContent = __(
					'The preview uses an old version of the bridge: update it (v3) to get navigation and structure editing.',
					'leiho'
				);
			} else {
				hint.textContent = __( 'No sections found on this page.', 'leiho' );
			}
			els.structureTree.appendChild( hint );
		}
	}

	function selectNode( id, options ) {
		state.selection = id;
		els.structureTree.querySelectorAll( '.leiho-tree-node' ).forEach( function ( n ) {
			var active = n.dataset.node === id;
			n.classList.toggle( 'active', active );
			if ( n.parentElement ) {
				n.parentElement.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			}
		} );
		renderInspector();
		if ( 'page' !== id && 0 !== id.indexOf( 'row:' ) && ! ( options && options.fromFrame ) ) {
			postToFrame( { type: 'focusSection', id: id } );
		}
		if ( options && options.fromFrame ) {
			switchTab( 'structure' );
		}
	}

	function onFieldFocusFromFrame( postId, path ) {
		var top = path.split( '.' )[ 0 ];
		var owner = null;
		state.sections.forEach( function ( section ) {
			( section.fields || [] ).forEach( function ( f ) {
				if ( String( f.post ) === postId && f.path === path ) {
					owner = section.id;
				}
			} );
		} );
		selectNode( owner || 'page', { fromFrame: true } );
		// Cible d'abord la cellule exacte (ligne de conteneur comprise), sinon le champ racine.
		focusPanelField( fieldKey( postId, path ), fieldKey( postId, top ) );
	}

	/* ------------------------------------------------------------------ *
	 * Inspecteur (panneau de droite)
	 * ------------------------------------------------------------------ */

	// Champs (top-level, dédupliqués) de la sélection courante, groupés.
	// Chaque entrée : { field, only } — only = Set d'index de lignes quand la
	// section ne référence qu'une partie d'un conteneur (inspecteur ciblé).
	function fieldsForSelection() {
		var groups = []; // [{ title, entries: [{ field, only }] }]

		function push( groupTitle, field, rowIndex ) {
			var group = groups.find( function ( g ) {
				return g.title === groupTitle;
			} );
			if ( ! group ) {
				group = { title: groupTitle, entries: [] };
				groups.push( group );
			}
			var entry = group.entries.find( function ( e ) {
				return e.field === field;
			} );
			if ( ! entry ) {
				entry = { field: field, only: null };
				group.entries.push( entry );
				if ( 'repeater' === field.type || 'flexible_content' === field.type ) {
					entry.only = new Set();
				}
			}
			if ( entry.only ) {
				if ( undefined === rowIndex || isNaN( rowIndex ) ) {
					entry.only = null; // Référence globale : toutes les lignes.
				} else {
					entry.only.add( rowIndex );
				}
			}
		}

		// Ligne de structure sélectionnée après une modification structurelle.
		if ( 0 === String( state.selection ).indexOf( 'row:' ) ) {
			var parts = state.selection.split( ':' );
			var host = layoutHosts().find( function ( h ) {
				return h.key === parts[ 1 ] + ':' + parts[ 2 ];
			} );
			if ( host ) {
				var field = host.resolved.topField;
				push( field._group, field, Number( parts[ 3 ] ) );
			}
			return groups;
		}

		if ( 'page' === state.selection ) {
			// La page : champs du post principal hors sections (titre, SEO, meta…).
			var covered = coveredTopPaths();
			var main = state.post ? state.schemas[ String( state.post.id ) ] : null;
			if ( main ) {
				main.groups.forEach( function ( group ) {
					group.fields.forEach( function ( f ) {
						// Contenu, extrait, taxonomies, adresse… : formulaire de
						// Collections seulement, sauf quand le site les annote
						// (data-wp-field="_content") : la page les montre alors.
						if ( f.form_only && ! FORM && ! state.knownFields[ fieldKey( f._post, f.path ) ] ) {
							return;
						}
						if ( ! covered[ fieldKey( f._post, f.path ) ] ) {
							push( group.title, f );
						}
					} );
				} );
			}
			return groups;
		}

		var section = state.sections.find( function ( s ) {
			return s.id === state.selection;
		} );
		( section && section.fields ? section.fields : [] ).forEach( function ( f ) {
			var segments = f.path.split( '.' );
			var field = state.fields[ fieldKey( f.post, segments[ 0 ] ) ];
			if ( field ) {
				var schema = state.schemas[ field._post ];
				var origin =
					schema && schema._global
						? /* translators: %s: field group name. */
						  sprintf( __( '%s — global', 'leiho' ), field._group )
						: field._group;
				push( origin, field, segments.length > 1 ? Number( segments[ 1 ] ) : undefined );
			}
		} );
		return groups;
	}

	// Paths (post-scopés) du post principal couverts par une section.
	function coveredTopPaths() {
		var covered = {};
		state.sections.forEach( function ( section ) {
			( section.fields || [] ).forEach( function ( f ) {
				covered[ fieldKey( f.post, f.path.split( '.' )[ 0 ] ) ] = true;
			} );
		} );
		return covered;
	}

	function renderInspector() {
		state.tinymceIds.forEach( function ( id ) {
			if ( window.wp && window.wp.editor && window.wp.editor.remove ) {
				window.wp.editor.remove( id );
			}
		} );
		state.tinymceIds = [];

		els.panel.innerHTML = '';
		els.panel.setAttribute( 'role', 'region' );
		els.panel.setAttribute( 'aria-label', __( 'Selected fields', 'leiho' ) );

		if ( ! state.post ) {
			var empty = document.createElement( 'div' );
			empty.className = 'leiho-panel-empty';
			if ( FORM ) {
				empty.classList.add( 'leiho-panel-empty--entry' );
				var heading = document.createElement( 'strong' );
				heading.textContent = __( 'Select an entry', 'leiho' );
				var hint = document.createElement( 'span' );
				hint.textContent = __( 'Pick an entry in the list to edit its fields here.', 'leiho' );
				empty.appendChild( heading );
				empty.appendChild( hint );
			} else {
				empty.textContent = __( 'Pick a page in the Pages panel.', 'leiho' );
			}
			els.panel.appendChild( empty );
			return;
		}

		// En-tête : sélection courante.
		var header = document.createElement( 'div' );
		header.className = 'leiho-inspector-head';
		var section = state.sections.find( function ( s ) {
			return s.id === state.selection;
		} );
		var title = document.createElement( 'h2' );
		title.textContent = section ? section.label : state.post.title || __( 'Page', 'leiho' );
		header.appendChild( title );
		var subtitle = document.createElement( 'p' );
		subtitle.textContent = section
			? __( 'Fields in this section', 'leiho' )
			: FORM
			? __( 'All the fields of this content', 'leiho' )
			: __( 'Page fields (outside sections)', 'leiho' );
		header.appendChild( subtitle );
		els.panel.appendChild( header );

		var groups = fieldsForSelection();

		if ( ! groups.length ) {
			var none = document.createElement( 'div' );
			none.className = 'leiho-panel-empty';
			none.textContent = __( 'No editable fields here.', 'leiho' );
			els.panel.appendChild( none );
			return;
		}

		groups.forEach( function ( group ) {
			var sectionEl = document.createElement( 'section' );
			sectionEl.className = 'leiho-group';
			var headingId = uid( 'group' );

			var h = document.createElement( 'h3' );
			h.id = headingId;
			h.textContent = group.title;
			sectionEl.setAttribute( 'aria-labelledby', headingId );
			sectionEl.appendChild( h );

			group.entries.forEach( function ( entry ) {
				sectionEl.appendChild( renderField( entry.field, entry.only ) );
			} );

			els.panel.appendChild( sectionEl );
		} );
	}

	function focusPanelField( key, fallbackKey ) {
		var wrap = els.panel.querySelector( '[data-key="' + key + '"]' );
		if ( ! wrap && fallbackKey ) {
			wrap = els.panel.querySelector( '[data-key="' + fallbackKey + '"]' );
		}
		if ( ! wrap ) {
			return;
		}
		wrap.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		wrap.classList.add( 'leiho-field-flash' );
		setTimeout( function () {
			wrap.classList.remove( 'leiho-field-flash' );
		}, 1200 );
		var input = wrap.querySelector( 'input, textarea, select' );
		if ( input && 'checkbox' !== input.type && 'color' !== input.type ) {
			input.focus( { preventScroll: true } );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Rendu des champs
	 * ------------------------------------------------------------------ */

	function isFieldVisible( field ) {
		var key = fieldKey( field._post, field.path );
		var prefix = key + '.';
		return Object.keys( state.knownFields ).some( function ( k ) {
			return k === key || 0 === k.indexOf( prefix );
		} );
	}

	/**
	 * Contexte d'édition d'une valeur : lecture, écriture, méta d'affichage.
	 * Le même contexte sert au champ racine et à n'importe quelle cellule
	 * imbriquée — c'est ce qui rend les conteneurs récursifs.
	 */
	function makeCtx( topField, def, path, accessors ) {
		return {
			topField: topField,
			def: def,
			path: path,
			read: accessors.read,
			readMeta: accessors.readMeta || function () {
				return undefined;
			},
			// Normalisation à l'affichage (tableau/objet manquant) : surtout pas
			// un write, sinon ouvrir une page suffirait à la marquer modifiée.
			init: function ( value, meta ) {
				accessors.write( value );
				if ( undefined !== meta && accessors.writeMeta ) {
					accessors.writeMeta( meta );
				}
			},
			write: function ( value, meta, structural ) {
				accessors.write( value );
				if ( undefined !== meta && accessors.writeMeta ) {
					accessors.writeMeta( meta );
				}
				markDirty( topField._post, topField.path, topField.value );
				if ( structural ) {
					state.structuralDirty[ fieldKey( topField._post, topField.path ) ] = true;
				}
				previewUpdate( topField, def, path, value, accessors.readMeta ? accessors.readMeta() : undefined );
				pushHistoryDebounced();
				setButtons();
			},
		};
	}

	function rootCtx( field ) {
		return makeCtx( field, field, field.path, {
			read: function () {
				return field.value;
			},
			write: function ( value ) {
				field.value = value;
			},
			readMeta: function () {
				return field.meta;
			},
			writeMeta: function ( meta ) {
				field.meta = meta;
			},
		} );
	}

	function childCtx( topField, def, path, holder, metaHolder, key ) {
		return makeCtx( topField, def, path, {
			read: function () {
				return holder[ key ];
			},
			write: function ( value ) {
				holder[ key ] = value;
			},
			readMeta: function () {
				return metaHolder ? metaHolder[ key ] : undefined;
			},
			writeMeta: function ( meta ) {
				if ( metaHolder ) {
					metaHolder[ key ] = meta;
				}
			},
		} );
	}

	function renderField( field, onlyRows ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'leiho-field';
		wrap.dataset.key = fieldKey( field._post, field.path );

		var controlId = uid( 'field' );
		var label = document.createElement( 'label' );
		label.className = 'leiho-field-label';
		label.setAttribute( 'for', controlId );
		var chip = document.createElement( 'span' );
		chip.className = 'leiho-field-chip';
		chip.textContent = field.label + ( field.required ? ' *' : '' );
		label.appendChild( chip );
		wrap.appendChild( label );

		if ( ! FORM && false !== field.supported && ! isFieldVisible( field ) ) {
			var badge = document.createElement( 'span' );
			badge.className = 'leiho-field-badge';
			badge.textContent = __( 'not on this page', 'leiho' );
			badge.title = __( 'This field isn’t shown anywhere on this page, so it can’t be previewed live.', 'leiho' );
			label.appendChild( badge );
		}

		if ( false === field.supported ) {
			wrap.classList.add( 'leiho-field-unsupported' );
			var note = document.createElement( 'p' );
			note.className = 'leiho-field-note';
			note.textContent = cfg.simple
				? __( 'This field can’t be edited here.', 'leiho' )
				: /* translators: %s: ACF field type (e.g. google_map). */
				  sprintf( __( 'The “%s” field type can’t be edited here.', 'leiho' ), field.type ) + ' ';
			if ( field.edit_url && ! cfg.simple ) {
				var link = document.createElement( 'a' );
				link.href = field.edit_url;
				link.textContent = __( 'Edit in WordPress', 'leiho' );
				note.appendChild( link );
			}
			wrap.appendChild( note );
			return wrap;
		}

		var rootContext = rootCtx( field );
		var control = buildControl( rootContext, { onlyRows: onlyRows, id: controlId } );
		addAiTrigger( wrap, rootContext, field.label );
		if ( control ) {
			wrap.appendChild( control );
		}

		if ( field.help ) {
			var help = document.createElement( 'p' );
			help.className = 'leiho-field-help';
			help.id = controlId + '-help';
			help.textContent = field.help;
			wrap.appendChild( help );
			var described = wrap.querySelector( '#' + controlId );
			if ( described ) {
				described.setAttribute( 'aria-describedby', help.id );
			}
		}

		var error = document.createElement( 'p' );
		error.className = 'leiho-field-error';
		error.setAttribute( 'role', 'alert' );
		var messages = errorsFor( field._post, field.path );
		error.textContent = messages.join( ' ' );
		error.hidden = ! messages.length;
		if ( messages.length ) {
			wrap.classList.add( 'leiho-field--error' );
		}
		wrap.appendChild( error );

		return wrap;
	}

	/**
	 * Construit le contrôle d'édition d'une valeur, quel que soit son type et
	 * sa profondeur. Les conteneurs (repeater, group, flexible content) se
	 * rappellent sur leurs sous-champs.
	 */
	function buildControl( ctx, options ) {
		options = options || {};
		var def = ctx.def;
		var value = ctx.read();
		var input;

		function commit( v, meta, structural ) {
			ctx.write( v, meta, structural );
		}

		switch ( def.type ) {
			case 'repeater':
			case 'flexible_content':
				return buildRows( ctx, options.onlyRows );

			case 'group':
			case 'clone':
				return buildGroup( ctx );

			case 'wysiwyg':
				if ( def.blocks ) {
					return buildBlocksNotice( ctx );
				}
				return buildWysiwyg( ctx, options.id );

			case 'slug':
				return buildSlug( ctx, options.id );

			case 'image':
			case 'file':
				return buildMediaField( ctx, options.id );

			case 'gallery':
				return buildGallery( ctx );

			case 'link':
				return buildLink( ctx, options.id );

			case 'relationship':
			case 'taxonomy':
				if ( def.readonly ) {
					return buildReadonlyList( ctx );
				}
				return buildMultiSelect( ctx, options.id );

			case 'textarea':
				input = document.createElement( 'textarea' );
				input.rows = def.rows || 4;
				if ( def.code ) {
					// Champ Code : chasse fixe, pas de correcteur, tabulation insérée.
					input.className = 'leiho-mono';
					input.rows = Math.max( 6, Math.min( 18, String( value || '' ).split( '\n' ).length + 1 ) );
					input.spellcheck = false;
					input.setAttribute( 'wrap', 'off' );
					input.addEventListener( 'keydown', function ( e ) {
						if ( 'Tab' === e.key && ! e.shiftKey && ! e.altKey && ! e.metaKey && ! e.ctrlKey ) {
							e.preventDefault();
							var start = input.selectionStart, end = input.selectionEnd;
							input.value = input.value.slice( 0, start ) + '  ' + input.value.slice( end );
							input.selectionStart = input.selectionEnd = start + 2;
							commit( input.value );
						}
					} );
				}
				input.value = value || '';
				input.addEventListener( 'input', function () {
					commit( input.value );
				} );
				break;

			case 'select':
			case 'post_object':
				// Select multiple (Leiho Collections) : des choix, pas des ids.
				if ( 'select' === def.type && def.multiple ) {
					return buildMultiSelect( ctx, options.id );
				}
				input = document.createElement( 'select' );
				if ( ! def.required ) {
					var empty = document.createElement( 'option' );
					empty.value = '';
					empty.textContent = '—';
					input.appendChild( empty );
				}
				Object.keys( def.options || {} ).forEach( function ( key ) {
					var opt = document.createElement( 'option' );
					opt.value = key;
					opt.textContent = def.options[ key ];
					input.appendChild( opt );
				} );
				input.value = value === null || value === undefined ? '' : String( value );
				input.addEventListener( 'change', function () {
					var meta = 'post_object' === def.type
						? { label: input.options[ input.selectedIndex ] ? input.options[ input.selectedIndex ].textContent : '' }
						: undefined;
					commit( input.value, meta );
				} );
				break;

			case 'true_false':
				var toggleLabel = document.createElement( 'label' );
				toggleLabel.className = 'leiho-toggle leiho-toggle--switch';
				input = document.createElement( 'input' );
				input.type = 'checkbox';
				input.id = options.id || uid( 'check' );
				input.checked = !! value;
				input.disabled = !! def.readonly;
				input.addEventListener( 'change', function () {
					commit( input.checked );
				} );
				toggleLabel.appendChild( input );
				toggleLabel.appendChild( document.createTextNode( ' ' + __( 'Enabled', 'leiho' ) ) );
				return toggleLabel;

			case 'number':
			case 'range':
				input = document.createElement( 'input' );
				input.type = 'range' === def.type ? 'range' : 'number';
				if ( undefined !== def.min ) {
					input.min = def.min;
				}
				if ( undefined !== def.max && def.max ) {
					input.max = def.max;
				}
				if ( def.step ) {
					input.step = def.step;
				}
				input.value = value === null || value === undefined ? '' : value;
				input.addEventListener( 'input', function () {
					commit( input.value );
				} );
				break;

			case 'date_picker':
				input = document.createElement( 'input' );
				input.type = 'date';
				input.value = toInputDate( value );
				input.addEventListener( 'change', function () {
					commit( input.value );
				} );
				break;

			case 'date_time_picker':
				input = document.createElement( 'input' );
				input.type = 'datetime-local';
				input.value = String( value || '' ).replace( ' ', 'T' ).slice( 0, 16 );
				input.addEventListener( 'change', function () {
					commit( input.value.replace( 'T', ' ' ) );
				} );
				break;

			case 'time_picker':
				input = document.createElement( 'input' );
				input.type = 'time';
				input.value = String( value || '' ).slice( 0, 5 );
				input.addEventListener( 'change', function () {
					commit( input.value );
				} );
				break;

			default: // text, url, email, oembed, page_link.
				input = document.createElement( 'input' );
				input.type =
					'url' === def.type || 'oembed' === def.type || 'page_link' === def.type
						? 'url'
						: 'email' === def.type
						? 'email'
						: 'text';
				input.value = value || '';
				input.addEventListener( 'input', function () {
					commit( input.value );
				} );
		}

		input.id = options.id || uid( 'input' );
		// Traduction : le texte d'origine en indication tant que le champ est vide.
		if ( def.original && ( 'TEXTAREA' === input.tagName || 'text' === input.type ) ) {
			input.placeholder = def.original;
		}
		if ( def.required ) {
			input.setAttribute( 'aria-required', 'true' );
		}

		// Adresse saisie sans schéma (« exemple.fr », « contact@… ») : on la
		// complète en quittant le champ, comme le fera tout navigateur.
		if ( 'url' === input.type ) {
			input.addEventListener( 'blur', function () {
				var fixed = normalizeUrl( input.value );
				if ( fixed !== input.value ) {
					input.value = fixed;
					commit( fixed );
				}
			} );
		}

		// Limite de caractères posée dans ACF : on l'applique et on l'affiche.
		// Sans limite (extrait), le compteur indique seulement la longueur.
		if ( ( def.max_length || def.counter ) && ( 'INPUT' === input.tagName || 'TEXTAREA' === input.tagName ) ) {
			if ( def.max_length ) {
				input.maxLength = def.max_length;
			}
			var counter = document.createElement( 'span' );
			counter.className = 'leiho-counter';
			counter.setAttribute( 'aria-live', 'polite' );
			var syncCounter = function () {
				if ( ! def.max_length ) {
					/* translators: %d: number of characters typed. */
					counter.textContent = sprintf( _n( '%d character', '%d characters', input.value.length, 'leiho' ), input.value.length );
					return;
				}
				var left = def.max_length - input.value.length;
				counter.textContent = input.value.length + ' / ' + def.max_length;
				counter.classList.toggle( 'is-near', left <= Math.max( 5, def.max_length * 0.1 ) );
			};
			input.addEventListener( 'input', syncCounter );
			syncCounter();
			var wrap = document.createElement( 'div' );
			wrap.className = 'leiho-counted';
			wrap.appendChild( input );
			wrap.appendChild( counter );
			input.addEventListener( 'focus', function () {
				postToFrame( { type: 'focusField', postId: ctx.topField._post, path: ctx.path } );
			} );
			return wrap;
		}
		input.addEventListener( 'focus', function () {
			postToFrame( { type: 'focusField', postId: ctx.topField._post, path: ctx.path } );
		} );

		return input;
	}

	/**
	 * Complète une adresse saisie à la main : « exemple.fr » → https://,
	 * « nom@exemple.fr » → mailto:. Les liens relatifs et ancres restent tels quels.
	 */
	function normalizeUrl( value ) {
		var url = String( value || '' ).trim();
		if ( ! url || /^([a-z][a-z0-9+.-]*:\/\/|(mailto|tel|sms):|\/|#|\?)/i.test( url ) ) {
			return url;
		}
		if ( /^[^\s@\/]+@[^\s@\/]+\.[^\s@\/]+$/.test( url ) ) {
			return 'mailto:' + url;
		}
		if ( /^\+?[\d\s.-]{6,}$/.test( url ) ) {
			return 'tel:' + url.replace( /[\s.-]/g, '' );
		}
		return 'https://' + url;
	}

	// ACF stocke les dates en Ymd ; <input type="date"> attend Y-m-d.
	function toInputDate( value ) {
		var raw = String( value || '' );
		if ( /^\d{8}$/.test( raw ) ) {
			return raw.slice( 0, 4 ) + '-' + raw.slice( 4, 6 ) + '-' + raw.slice( 6, 8 );
		}
		return raw.slice( 0, 10 );
	}

	function buildGroup( ctx ) {
		var box = document.createElement( 'div' );
		box.className = 'leiho-group-field';

		var value = ctx.read();
		var meta = ctx.readMeta();
		if ( ! value || 'object' !== typeof value ) {
			value = {};
			ctx.init( value, meta && 'object' === typeof meta ? meta : {} );
		}
		if ( ! meta || 'object' !== typeof meta ) {
			meta = {};
		}

		( ctx.def.sub_fields || [] ).forEach( function ( sub ) {
			box.appendChild( renderCell( ctx.topField, sub, ctx.path + '.' + sub.path, value, meta ) );
		} );

		return box;
	}

	function renderCell( topField, sub, path, holder, metaHolder ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'leiho-subfield';
		wrap.dataset.key = fieldKey( topField._post, path );

		var id = uid( 'cell' );
		var label = document.createElement( 'label' );
		label.className = 'leiho-subfield-label';
		label.setAttribute( 'for', id );
		label.textContent = sub.label + ( sub.required ? ' *' : '' );
		wrap.appendChild( label );

		if ( false === sub.supported ) {
			var note = document.createElement( 'p' );
			note.className = 'leiho-field-note';
			/* translators: %s: ACF field type (e.g. google_map). */
			note.textContent = sprintf( __( 'The “%s” field type can’t be edited here.', 'leiho' ), sub.type );
			wrap.appendChild( note );
			return wrap;
		}

		var ctx = childCtx( topField, sub, path, holder, metaHolder, sub.path );
		var control = buildControl( ctx, { id: id } );
		addAiTrigger( wrap, ctx, sub.label );
		if ( control ) {
			wrap.appendChild( control );
		}
		return wrap;
	}

	/* ------------------------------------------------------------------ *
	 * IA (ai.js) : menu des champs texte, contexte de l'entrée
	 * ------------------------------------------------------------------ */

	/**
	 * Bouton « IA » d'un champ texte, posé après son libellé. Le texte
	 * accepté passe par le contrôle lui-même (input, TinyMCE) : compteur,
	 * aperçu, brouillon local et historique d'annulation suivent.
	 */
	function addAiTrigger( wrap, ctx, label ) {
		var ai = window.LeihoAI;
		if ( ! ai || ! ai.isTextField( ctx.def ) ) {
			return;
		}
		var btn = ai.fieldTrigger( {
			postId: Number( ctx.topField._post ),
			path: ctx.path,
			def: ctx.def,
			label: ctx.path === ctx.topField.path ? label : composedLabel( ctx ),
			read: function () {
				var value = ctx.read();
				return null === value || undefined === value ? '' : String( value );
			},
			write: function ( value ) {
				aiWrite( wrap, ctx, value );
			},
			context: function () {
				return entryTexts( ctx.topField._post, ctx.path );
			},
		} );
		if ( btn ) {
			wrap.classList.add( 'has-ai' );
			var labelEl = wrap.querySelector( 'label' );
			wrap.insertBefore( btn, labelEl ? labelEl.nextSibling : wrap.firstChild );
		}
	}

	/** « Sections › #2 › Titre » pour une cellule. */
	function composedLabel( ctx ) {
		var parts = [ ctx.topField.label ];
		var def = ctx.topField;
		ctx.path.split( '.' ).slice( 1 ).forEach( function ( seg ) {
			if ( /^\d+$/.test( seg ) ) {
				parts.push( '#' + ( Number( seg ) + 1 ) );
				return;
			}
			var subs = def.sub_fields || [];
			( def.layouts || [] ).forEach( function ( l ) {
				subs = subs.concat( l.sub_fields || [] );
			} );
			var sub = subs.find( function ( f ) {
				return f.path === seg;
			} );
			if ( sub ) {
				parts.push( sub.label );
				def = sub;
			}
		} );
		return parts.join( ' › ' );
	}

	function aiWrite( wrap, ctx, value ) {
		if ( 'wysiwyg' === ctx.def.type ) {
			var area = wrap.querySelector( 'textarea' );
			var ed = area && window.tinymce ? window.tinymce.get( area.id ) : null;
			if ( ed && ! ed.isHidden() ) {
				ed.undoManager.transact( function () {
					ed.setContent( value );
				} );
				ed.fire( 'change' );
				ed.focus();
				return;
			}
			if ( area ) {
				area.value = value;
			}
			ctx.write( value, { rendered: value } );
			return;
		}
		var input = wrap.querySelector( 'input:not([type="checkbox"]):not([type="radio"]), textarea' );
		if ( input ) {
			input.value = value;
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.focus();
			return;
		}
		ctx.write( value );
	}

	/**
	 * Textes de l'entrée tels qu'ils sont dans l'éditeur (changements non
	 * enregistrés compris) : contexte envoyé à l'IA.
	 */
	function entryTexts( postId, skipPath ) {
		var out = [];
		var schema = state.schemas[ String( postId ) ];
		if ( ! schema ) {
			return out;
		}
		schema.groups.forEach( function ( group ) {
			group.fields.forEach( function ( field ) {
				if ( false === field.supported ) {
					return;
				}
				walkField( field, field.value, field.meta, field.path, function ( path, display, type ) {
					if ( out.length >= 60 || path === skipPath || [ 'text', 'textarea', 'wysiwyg' ].indexOf( type ) === -1 ) {
						return;
					}
					var text = String( display || '' );
					if ( 'wysiwyg' === type ) {
						text = htmlText( text );
					}
					text = text.replace( /\s+/g, ' ' ).trim();
					if ( text ) {
						out.push( { path: path, label: path === field.path ? field.label : field.label + ' › ' + path.split( '.' ).slice( 1 ).join( ' › ' ), value: text.slice( 0, 1500 ) } );
					}
				} );
			} );
		} );
		return out;
	}

	/* ------------------------------------------------------------------ *
	 * Conteneurs à lignes : repeater et flexible content
	 * ------------------------------------------------------------------ */

	function buildRows( ctx, onlyRows ) {
		var def = ctx.def;
		var flexible = 'flexible_content' === def.type;

		var rows = ctx.read();
		var meta = ctx.readMeta();
		if ( ! Array.isArray( rows ) || ! Array.isArray( meta ) ) {
			rows = Array.isArray( rows ) ? rows : [];
			meta = Array.isArray( meta ) ? meta : [];
			ctx.init( rows, meta );
		}

		var container = document.createElement( 'div' );
		container.className = 'leiho-repeater';

		var list = document.createElement( 'div' );
		container.appendChild( list );

		// Vue ciblée (section sélectionnée) : seules ses lignes. Un Set couvrant
		// toutes les lignes = vue complète.
		var only = onlyRows && onlyRows.size && onlyRows.size < rows.length ? onlyRows : null;

		var adder = flexible ? buildLayoutAdder() : buildRowAdder();
		adder.hidden = !! only; // Vue ciblée : pas d'action structurelle.
		container.appendChild( adder );

		if ( only ) {
			var expand = document.createElement( 'button' );
			expand.type = 'button';
			expand.className = 'leiho-repeater-expand';
			/* translators: %d: total number of rows. */
			expand.textContent = sprintf( __( 'Show all rows (%d)', 'leiho' ), rows.length );
			expand.addEventListener( 'click', function () {
				container.replaceWith( buildRows( ctx, null ) );
			} );
			container.appendChild( expand );
		}

		function commitRows( structural ) {
			ctx.write( rows, meta, structural );
			if ( structural ) {
				state.structureStale = true;
			}
		}

		function subsFor( row ) {
			return flexible ? rowSubs( def, row ) : def.sub_fields || [];
		}

		function emptyRow( layout ) {
			var row = emptyRowFor( layout ? layout.sub_fields : def.sub_fields );
			if ( layout ) {
				row._layout = layout.name;
			}
			return row;
		}

		function buildRowAdder() {
			var add = document.createElement( 'button' );
			add.type = 'button';
			add.className = 'leiho-repeater-add';
			add.textContent = __( '+ Add a row', 'leiho' );
			add.addEventListener( 'click', function () {
				rows.push( emptyRow( null ) );
				meta.push( {} );
				commitRows( true );
				renderRows();
			} );
			return add;
		}

		function buildLayoutAdder() {
			var box = document.createElement( 'div' );
			box.className = 'leiho-flex-add';

			var select = document.createElement( 'select' );
			select.setAttribute( 'aria-label', __( 'Type of block to add', 'leiho' ) );
			( def.layouts || [] ).forEach( function ( layout ) {
				var opt = document.createElement( 'option' );
				opt.value = layout.name;
				opt.textContent = layout.label;
				select.appendChild( opt );
			} );
			box.appendChild( select );

			var add = document.createElement( 'button' );
			add.type = 'button';
			add.className = 'leiho-repeater-add';
			add.textContent = __( '+ Add a block', 'leiho' );
			add.addEventListener( 'click', function () {
				var layout = ( def.layouts || [] ).find( function ( l ) {
					return l.name === select.value;
				} );
				if ( ! layout ) {
					return;
				}
				rows.push( emptyRow( layout ) );
				meta.push( {} );
				commitRows( true );
				renderRows();
				/* translators: %s: block type name. */
				announceToScreenReader( sprintf( __( '“%s” block added.', 'leiho' ), layout.label ) );
			} );
			box.appendChild( add );

			return box;
		}

		function rowTitle( row, i ) {
			if ( ! flexible ) {
				/* translators: %d: row number. */
				return sprintf( __( 'Row %d', 'leiho' ), i + 1 );
			}
			var layout = layoutOf( def, row );
			/* translators: 1: block type name, 2: block number. */
			return sprintf( __( '%1$s — %2$d', 'leiho' ), layout ? layout.label : row._layout, i + 1 );
		}

		function renderRows() {
			list.innerHTML = '';
			rows.forEach( function ( row, i ) {
				if ( only && ! only.has( i ) ) {
					return;
				}
				list.appendChild( renderRow( row, i ) );
			} );
			var max = def.max || 0;
			var addBtn = adder.querySelector( 'button' ) || adder;
			if ( addBtn && addBtn.tagName === 'BUTTON' ) {
				addBtn.disabled = max > 0 && rows.length >= max;
			}
		}

		function renderRow( row, i ) {
			var card = document.createElement( 'div' );
			card.className = 'leiho-repeater-row';
			card.setAttribute( 'role', 'group' );
			card.setAttribute( 'aria-label', rowTitle( row, i ) );

			var head = document.createElement( 'div' );
			head.className = 'leiho-repeater-head';

			var title = document.createElement( 'span' );
			title.className = 'leiho-repeater-title';
			title.textContent = rowTitle( row, i );
			head.appendChild( title );

			var actions = document.createElement( 'span' );
			actions.className = 'leiho-repeater-actions';
			actions.hidden = !! only; // Vue ciblée : valeurs uniquement.
			[
				{
					label: '↑',
					title: __( 'Move up', 'leiho' ),
					disabled: 0 === i,
					run: function () {
						move( i, -1 );
					},
				},
				{
					label: '↓',
					title: __( 'Move down', 'leiho' ),
					disabled: i === rows.length - 1,
					run: function () {
						move( i, 1 );
					},
				},
				{
					label: '⧉',
					title: __( 'Duplicate', 'leiho' ),
					disabled: def.max > 0 && rows.length >= def.max,
					run: function () {
						rows.splice( i + 1, 0, clone( row ) );
						meta.splice( i + 1, 0, clone( meta[ i ] || {} ) );
						commitRows( true );
						renderRows();
					},
				},
				{
					label: '×',
					title: __( 'Delete', 'leiho' ),
					disabled: rows.length <= ( def.min || 0 ),
					run: function () {
						rows.splice( i, 1 );
						meta.splice( i, 1 );
						commitRows( true );
						renderRows();
					},
				},
			].forEach( function ( a ) {
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'leiho-repeater-btn';
				b.textContent = a.label;
				b.title = a.title;
				/* translators: 1: action (e.g. “Move up”), 2: row name. */
				b.setAttribute( 'aria-label', sprintf( __( '%1$s: %2$s', 'leiho' ), a.title, rowTitle( row, i ) ) );
				b.disabled = a.disabled;
				b.addEventListener( 'click', a.run );
				actions.appendChild( b );
			} );
			head.appendChild( actions );
			card.appendChild( head );

			if ( ! meta[ i ] ) {
				meta[ i ] = {};
			}

			subsFor( row ).forEach( function ( sub ) {
				card.appendChild(
					renderCell( ctx.topField, sub, ctx.path + '.' + i + '.' + sub.path, row, meta[ i ] )
				);
			} );

			return card;
		}

		function move( i, dir ) {
			var j = i + dir;
			if ( j < 0 || j >= rows.length ) {
				return;
			}
			var tmp = rows[ i ];
			rows[ i ] = rows[ j ];
			rows[ j ] = tmp;
			var tm = meta[ i ];
			meta[ i ] = meta[ j ];
			meta[ j ] = tm;
			commitRows( true );
			renderRows();
		}

		renderRows();
		return container;
	}

	/* ------------------------------------------------------------------ *
	 * Contrôles spécialisés
	 * ------------------------------------------------------------------ */

	/** Styles de la zone éditable de TinyMCE (iframe) : jetons de Leiho. */
	function editorContentStyle() {
		var host = els.panel || document.body;
		var css = window.getComputedStyle( host );
		function token( name, fallback ) {
			var v = css.getPropertyValue( name ).trim();
			return v || fallback;
		}
		return (
			'html,body{background:' + token( '--leiho-surface', '#ffffff' ) + ';color:' + token( '--leiho-ink', '#171717' ) + ';}' +
			'body{font-family:-apple-system,BlinkMacSystemFont,"Inter","Segoe UI",system-ui,sans-serif;font-size:15px;line-height:1.6;margin:12px 16px;}' +
			'a{color:' + token( '--leiho-accent-ink', '#3d6b00' ) + ';}' +
			// Chaque paragraphe prend le sens de son texte (hébreu à droite, anglais à gauche).
			'p,h1,h2,h3,h4,h5,h6,li,blockquote,div{unicode-bidi:plaintext;}' +
			'blockquote{margin:0 0 1em;padding-inline-start:14px;border-inline-start:3px solid ' + token( '--leiho-line-strong', '#cccccc' ) + ';color:' + token( '--leiho-muted', '#555555' ) + ';}' +
			'::selection{background:' + token( '--leiho-accent-soft', 'rgba(197,255,62,.3)' ) + ';}' +
			// Galeries : vignettes en grille, un clic ouvre « Modifier les photos ».
			'figure.wp-block-gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(84px,1fr));gap:6px;margin:0 0 1em;padding:30px 8px 8px;position:relative;border:1px dashed ' + token( '--leiho-line-strong', '#cccccc' ) + ';border-radius:8px;background:' + token( '--leiho-input', 'rgba(0,0,0,.05)' ) + ';cursor:pointer;}' +
			'figure.wp-block-gallery::before{content:' + JSON.stringify( __( 'Photo gallery — click to change the photos', 'leiho' ) ) + ';position:absolute;top:7px;left:10px;right:10px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:12px;font-weight:600;color:' + token( '--leiho-muted', '#555555' ) + ';}' +
			'figure.wp-block-gallery figure{margin:0;}' +
			'figure.wp-block-gallery img{display:block;width:100%;height:auto;aspect-ratio:1;object-fit:cover;border-radius:5px;}' +
			'figure.wp-block-gallery figcaption{grid-column:1/-1;font-size:13px;}' +
			// Blocs de l'éditeur de blocs que Leiho ne modifie pas (Leiho_Blocks).
			'.leiho-locked-block{margin:0 0 1em;padding:10px 12px;border:1px dashed ' + token( '--leiho-line-strong', '#cccccc' ) + ';border-radius:8px;background:' + token( '--leiho-input', 'rgba(0,0,0,.05)' ) + ';color:' + token( '--leiho-muted', '#555555' ) + ';font-size:13px;line-height:1.5;cursor:default;user-select:none;}' +
			'.leiho-locked-block strong{color:' + token( '--leiho-ink', '#171717' ) + ';font-weight:600;}'
		);
	}

	/**
	 * Émoji affiché en image (Gmail, Outlook…) : son texte, sinon ''.
	 *
	 * @param {Element} el Élément <img>.
	 * @return {string}
	 */
	function emojiOfImage( el ) {
		var text = el.getAttribute( 'data-emoji' ) || el.getAttribute( 'alt' ) || '';
		return text.length <= 16 && /\p{Extended_Pictographic}/u.test( text ) ? text : '';
	}

	/**
	 * Texte brut d'un HTML collé, comme le module « paste » de TinyMCE le
	 * produit (sauts de ligne pour <br> et les blocs, ligne vide après un
	 * paragraphe), mais en gardant les émojis affichés en image.
	 *
	 * @param {string} html HTML du presse-papiers.
	 * @return {string|null} null si le collage ne contient aucun émoji en image.
	 */
	function pastedTextWithEmoji( html ) {
		if ( ! html || html.indexOf( '<img' ) === -1 ) {
			return null;
		}
		var doc = new DOMParser().parseFromString( html, 'text/html' );
		var found = false;
		Array.prototype.forEach.call( doc.querySelectorAll( 'img' ), function ( el ) {
			var emoji = emojiOfImage( el );
			if ( emoji ) {
				found = true;
				el.parentNode.replaceChild( doc.createTextNode( emoji ), el );
			}
		} );
		if ( ! found ) {
			return null;
		}
		var blocks = /^(P|DIV|H[1-6]|LI|UL|OL|BLOCKQUOTE|PRE|TABLE|TR|SECTION|ARTICLE|HEADER|FOOTER|ADDRESS|DL|DT|DD|FIGURE|FIGCAPTION|HR)$/;
		var skip = /^(SCRIPT|NOSCRIPT|STYLE|TEMPLATE|TEXTAREA|VIDEO|AUDIO|IFRAME|OBJECT)$/;
		var text = '';
		function walk( node ) {
			if ( 3 === node.nodeType ) {
				text += node.nodeValue.replace( /\s+/g, ' ' );
				return;
			}
			if ( 1 !== node.nodeType || skip.test( node.nodeName ) ) {
				return;
			}
			if ( 'BR' === node.nodeName ) {
				text += '\n';
				return;
			}
			for ( var child = node.firstChild; child; child = child.nextSibling ) {
				walk( child );
			}
			if ( blocks.test( node.nodeName ) && node.nextSibling ) {
				text += 'P' === node.nodeName ? '\n\n' : '\n';
			}
		}
		walk( doc.body );
		return text.replace( / *\n */g, '\n' ).replace( /\n{3,}/g, '\n\n' ).trim();
	}

	function buildWysiwyg( ctx, id ) {
		var container = document.createElement( 'div' );
		var textarea = document.createElement( 'textarea' );
		var editorId = id || uid( 'wys' );
		textarea.id = editorId;
		textarea.rows = 8;
		textarea.value = ctx.read() || '';
		container.appendChild( textarea );

		// Contenu principal d'un article (champ natif _content) : barre plus
		// complète, médiathèque, et enregistrement au format de l'éditeur
		// classique (paragraphes implicites, wpautop).
		var full = 'full' === ctx.def.toolbar;
		var editorApi = window.wp && window.wp.editor;
		var last = null;
		function normalizeHtml( html ) {
			return full && editorApi && editorApi.removep ? editorApi.removep( html ) : html;
		}
		var sync = debounce( function ( content ) {
			content = normalizeHtml( content );
			// Rien n'a changé (simple déplacement du curseur) : rien à enregistrer.
			if ( content === last ) {
				return;
			}
			last = content;
			if ( full ) {
				// Contenu principal : l'aperçu reçoit le HTML que WordPress en
				// rendra (paragraphes, galeries…), pas le texte brut de l'éditeur.
				ctx.write( content, {} );
				renderMainContentSoon( ctx.topField );
				return;
			}
			// L'aperçu reçoit le HTML brut ; le bridge le filtre comme
			// wp_kses_post() le fera à l'enregistrement (E3).
			ctx.write( content, { rendered: content } );
		}, 200 );
		var galleries = !! ( full && ctx.def.media );

		if ( editorApi && editorApi.initialize ) {
			setTimeout( function () {
				editorApi.initialize( editorId, {
					tinymce: {
						toolbar1: full
							? 'formatselect,bold,italic,link,unlink,bullist,numlist,blockquote,alignleft,aligncenter,undo,redo'
							: 'bold,italic,bullist,numlist,link,unlink,undo,redo',
						block_formats: full
							? __( 'Paragraph', 'leiho' ) + '=p;' + __( 'Heading 2', 'leiho' ) + '=h2;' + __( 'Heading 3', 'leiho' ) + '=h3;' + __( 'Heading 4', 'leiho' ) + '=h4'
							: undefined,
						// Coller depuis Word ou un autre site ne doit pas importer sa mise en forme.
						paste_as_text: true,
						menubar: false,
						statusbar: false,
						wpautop: full ? true : undefined,
						// Le texte édité prend les couleurs de Leiho (thème clair ou sombre).
						content_style: editorContentStyle(),
						height: full ? 360 : 180,
						setup: function ( ed ) {
							// Collé en texte brut, un émoji affiché en image (mails
							// Gmail, Outlook) disparaîtrait : on colle nous-mêmes
							// le texte en remettant l'émoji à sa place. Ce
							// gestionnaire passe avant celui du module « paste ».
							ed.on( 'paste', function ( e ) {
								var data = e.clipboardData;
								var text = data && data.getData ? pastedTextWithEmoji( data.getData( 'text/html' ) ) : null;
								if ( null === text ) {
									return;
								}
								e.preventDefault();
								ed.execCommand( 'mceInsertClipboardContent', false, { text: text } );
							} );
							if ( galleries ) {
								setupGalleries( ed, function () {
									sync( ed.getContent() );
								} );
							}
							ed.on( 'init', function () {
								last = normalizeHtml( ed.getContent() );
							} );
							ed.on( 'change keyup input undo redo', function () {
								sync( ed.getContent() );
							} );
						},
					},
					// Mode simplifié : pas d'onglet Code (HTML). WordPress ne crée
					// la barre « Ajouter un média » que si les quicktags sont là :
					// on les garde alors, et les onglets sont retirés plus bas.
					quicktags: cfg.simple && ! galleries ? false : { buttons: full ? 'strong,em,link,block,ul,ol,li,code' : 'strong,em,link,ul,ol,li' },
					mediaButtons: galleries,
				} );
				if ( cfg.simple ) {
					var tabs = document.querySelector( '#wp-' + editorId + '-wrap .wp-editor-tabs' );
					if ( tabs ) {
						tabs.remove();
					}
				}
				state.tinymceIds.push( editorId );
			}, 0 );
		} else {
			textarea.addEventListener( 'input', function () {
				sync( textarea.value );
			} );
		}

		return container;
	}

	/**
	 * Contenu écrit avec l'éditeur de blocs : pas réécrit ici (les
	 * commentaires de blocs ne survivraient pas forcément à un éditeur
	 * classique). Aperçu en texte et lien vers l'éditeur WordPress.
	 */
	function buildBlocksNotice( ctx ) {
		var box = document.createElement( 'div' );
		box.className = 'leiho-blocks-notice';
		var p = document.createElement( 'p' );
		p.textContent = __( 'This content was written with the WordPress block editor. To keep its blocks intact, edit it in WordPress.', 'leiho' );
		box.appendChild( p );
		if ( ctx.def.preview ) {
			var excerpt = document.createElement( 'p' );
			excerpt.className = 'leiho-blocks-notice__excerpt';
			excerpt.textContent = ctx.def.preview;
			box.appendChild( excerpt );
		}
		if ( ctx.def.edit_url ) {
			var link = document.createElement( 'a' );
			link.className = 'leiho-btn leiho-btn--quiet';
			link.href = ctx.def.edit_url;
			link.textContent = __( 'Open in the WordPress editor', 'leiho' );
			box.appendChild( link );
		}
		return box;
	}

	/** Valeurs d'un champ que l'utilisateur ne peut pas modifier (droits). */
	function buildReadonlyList( ctx ) {
		var p = document.createElement( 'p' );
		p.className = 'leiho-field-note';
		var meta = ctx.readMeta() || {};
		var labels = ( meta.items || [] ).map( function ( item ) {
			return item.label;
		} );
		p.textContent = labels.length ? labels.join( ', ' ) : '—';
		return p;
	}

	function slugify( text ) {
		return String( text || '' )
			.toLowerCase()
			.normalize( 'NFD' )
			.replace( /[\u0300-\u036f]/g, '' )
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-+|-+$/g, '' );
	}

	/** Adresse (slug) avec l'aperçu de l'URL complète. */
	function buildSlug( ctx, id ) {
		var box = document.createElement( 'div' );
		var input = document.createElement( 'input' );
		input.type = 'text';
		input.id = id || uid( 'slug' );
		input.value = ctx.read() || '';
		input.spellcheck = false;
		input.autocomplete = 'off';
		var original = input.value;
		var url = ( ctx.readMeta() || {} ).url || '';
		var preview = document.createElement( 'span' );
		preview.className = 'leiho-slug-preview';

		function base() {
			var trimmed = url.replace( /\/+$/, '' );
			var cut = trimmed.lastIndexOf( '/' );
			if ( original && cut !== -1 && trimmed.slice( cut + 1 ) === original ) {
				return trimmed.slice( 0, cut + 1 );
			}
			return trimmed ? trimmed + '/' : '/';
		}
		function render() {
			preview.textContent = '';
			if ( ! url ) {
				preview.hidden = true;
				return;
			}
			preview.hidden = false;
			preview.appendChild( document.createTextNode( base() ) );
			var strong = document.createElement( 'strong' );
			strong.textContent = slugify( input.value ) || '…';
			preview.appendChild( strong );
			preview.appendChild( document.createTextNode( /\/$/.test( url ) ? '/' : '' ) );
		}
		input.addEventListener( 'input', function () {
			ctx.write( input.value );
			render();
		} );
		input.addEventListener( 'blur', function () {
			var clean = slugify( input.value );
			if ( clean !== input.value ) {
				input.value = clean;
				ctx.write( clean );
				render();
			}
		} );
		box.appendChild( input );
		box.appendChild( preview );
		render();
		return box;
	}

	function pickMedia( options ) {
		return new Promise( function ( resolve ) {
			if ( ! window.wp || ! window.wp.media ) {
				toast( __( 'The media library isn’t available.', 'leiho' ), true );
				resolve( null );
				return;
			}
			var frame = window.wp.media( options );
			if ( options.current ) {
				// Ouvre la médiathèque avec l'image actuelle déjà sélectionnée.
				frame.on( 'open', function () {
					var selection = frame.state().get( 'selection' );
					var attachment = window.wp.media.attachment( options.current );
					attachment.fetch();
					selection.add( attachment );
				} );
			}
			frame.on( 'select', function () {
				var selection = frame.state().get( 'selection' );
				resolve(
					options.multiple
						? selection.toJSON()
						: selection.first().toJSON()
				);
			} );
			frame.open();
		} );
	}

	function buildMediaField( ctx, id ) {
		var isImage = 'image' === ctx.def.type;
		var container = document.createElement( 'div' );
		container.className = 'leiho-image-field';

		var preview = document.createElement( 'img' );
		preview.className = 'leiho-image-preview';
		preview.alt = '';
		var meta = ctx.readMeta() || {};
		preview.src = meta.url || '';
		preview.hidden = ! meta.url || ! isImage;
		container.appendChild( preview );

		var name = document.createElement( 'span' );
		name.className = 'leiho-file-name';
		name.textContent = isImage ? '' : meta.title || '';
		container.appendChild( name );

		var row = document.createElement( 'div' );
		row.className = 'leiho-image-actions';

		var choose = document.createElement( 'button' );
		choose.type = 'button';
		choose.className = 'leiho-btn leiho-btn--quiet';
		choose.id = id || uid( 'media' );
		choose.textContent = ctx.read()
			? __( 'Replace', 'leiho' )
			: isImage
			? __( 'Choose an image', 'leiho' )
			: __( 'Choose a file', 'leiho' );

		var remove = document.createElement( 'button' );
		remove.type = 'button';
		remove.className = 'leiho-image-remove';
		remove.textContent = __( 'Remove', 'leiho' );
		remove.hidden = ! ctx.read();

		function setMedia( attachment ) {
			var value = attachment ? attachment.id : 0;
			var nextMeta = {
				url: attachment ? attachment.url : '',
				title: attachment ? attachment.title : '',
			};
			preview.src = nextMeta.url;
			preview.hidden = ! nextMeta.url || ! isImage;
			name.textContent = isImage ? '' : nextMeta.title;
			remove.hidden = ! value;
			choose.textContent = value
				? __( 'Replace', 'leiho' )
				: isImage
				? __( 'Choose an image', 'leiho' )
				: __( 'Choose a file', 'leiho' );
			ctx.write( value, nextMeta );
		}

		var cropNote = document.createElement( 'p' );
		cropNote.className = 'leiho-field-note leiho-crop-note';
		cropNote.hidden = true;

		choose.addEventListener( 'click', function () {
			pickMedia( {
				title: isImage ? __( 'Choose an image', 'leiho' ) : __( 'Choose a file', 'leiho' ),
				multiple: false,
				library: isImage ? { type: 'image' } : {},
				current: ctx.read() || 0,
			} ).then( function ( attachment ) {
				if ( attachment ) {
					setMedia( attachment );
					warnCrop( attachment );
				}
			} );
		} );

		/**
		 * L'emplacement a un format fixé par la mise en page ; si l'image choisie
		 * en est très éloignée, elle sera recadrée. On le dit avant la surprise.
		 */
		function warnCrop( attachment ) {
			cropNote.hidden = true;
			var known = state.knownFields[ fieldKey( ctx.topField._post, ctx.path ) ];
			if ( ! isImage || ! known || ! known.ratio || ! attachment.width || ! attachment.height ) {
				return;
			}
			var imageRatio = attachment.width / attachment.height;
			if ( Math.abs( Math.log( imageRatio / known.ratio ) ) < 0.25 ) {
				return;
			}
			cropNote.textContent = sprintf(
				/* translators: 1: shape of the image slot (e.g. “wide (1.78:1)”), 2: shape of the chosen image. */
				__( 'This image will be cropped: the slot is %1$s, the image is %2$s. Check the framing in the preview.', 'leiho' ),
				describeRatio( known.ratio ),
				describeRatio( imageRatio )
			);
			cropNote.hidden = false;
		}

		remove.addEventListener( 'click', function () {
			setMedia( null );
		} );

		row.appendChild( choose );
		row.appendChild( remove );

		// Texte alternatif écrit par l'IA, enregistré sur l'image (médiathèque).
		var altBtn = isImage && window.LeihoAI ? window.LeihoAI.altTrigger( {
			attachmentId: function () {
				return Number( ctx.read() ) || 0;
			},
			postId: Number( ctx.topField._post ),
			context: ctx.def.label,
			small: true,
			onAccept: function ( text ) {
				var id = Number( ctx.read() ) || 0;
				return apiFetch( { path: '/wp/v2/media/' + id, method: 'POST', data: { alt_text: text } } ).then( function () {
					toast( __( 'Alternative text saved on the image.', 'leiho' ) );
				} );
			},
		} ) : null;
		if ( altBtn ) {
			altBtn.hidden = ! ctx.read();
			row.appendChild( altBtn );
			var setMediaBase = setMedia;
			setMedia = function ( attachment ) {
				setMediaBase( attachment );
				altBtn.hidden = ! attachment;
			};
		}

		container.appendChild( row );
		container.appendChild( cropNote );
		return container;
	}

	function formatRatio( n ) {
		return n.toLocaleString( LOCALE, { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}

	function describeRatio( ratio ) {
		if ( ratio > 1.15 ) {
			/* translators: %s: aspect ratio, e.g. 1.78 (as in 1.78:1). */
			return sprintf( __( 'wide (%s:1)', 'leiho' ), formatRatio( ratio ) );
		}
		if ( ratio < 0.87 ) {
			/* translators: %s: aspect ratio, e.g. 1.50 (as in 1:1.50). */
			return sprintf( __( 'tall (1:%s)', 'leiho' ), formatRatio( 1 / ratio ) );
		}
		return __( 'almost square', 'leiho' );
	}

	function buildGallery( ctx ) {
		function items() {
			var meta = ctx.readMeta() || {};
			return Array.isArray( meta.items ) ? meta.items : [];
		}
		var editor = galleryEditor( items(), function ( list ) {
			ctx.write(
				list.map( function ( item ) {
					return item.id;
				} ),
				{ items: list },
				// Bridge 6 : la galerie se refait en direct. Avant : rechargement après save.
				state.bridgeVersion < 6
			);
		} );
		editor.el.classList.add( 'leiho-gallery-field' );
		return editor.el;
	}

	/* ------------------------------------------------------------------ *
	 * Galeries : gestionnaire de photos (champ galerie, galerie du contenu)
	 * ------------------------------------------------------------------ */

	/** Image de la médiathèque → élément de galerie (vignette, aperçu, texte alternatif). */
	function galleryItemFromAttachment( att ) {
		var sizes = att.sizes || {};
		var thumb = sizes.medium || sizes.thumbnail || sizes.large || sizes.full || {};
		var large = sizes.large || sizes.full || { url: att.url, width: att.width, height: att.height };
		return {
			id: att.id,
			url: thumb.url || att.url,
			title: att.title || '',
			alt: att.alt || '',
			preview: large.url || att.url,
			width: large.width || 0,
			height: large.height || 0,
		};
	}

	/**
	 * Grille de photos : ajouter plusieurs photos d'un coup, réordonner
	 * (glisser-déposer, ou flèches au clavier), retirer. Aucun réglage de
	 * mise en page : le site décide.
	 *
	 * @param {Array}    initial  Éléments { id, url, title, alt, preview… }.
	 * @param {Function} onChange Appelée avec la nouvelle liste.
	 * @return {{ el: Element, items: Function }}
	 */
	function galleryEditor( initial, onChange ) {
		var list = ( initial || [] ).slice();
		var container = document.createElement( 'div' );
		container.className = 'leiho-gallery-editor';

		var grid = document.createElement( 'ul' );
		grid.className = 'leiho-gallery-grid';
		container.appendChild( grid );

		var empty = document.createElement( 'p' );
		empty.className = 'leiho-field-note';
		empty.textContent = __( 'No photos yet.', 'leiho' );
		container.appendChild( empty );

		var dragFrom = -1;

		function commit( next, focusIndex ) {
			list = next;
			render( focusIndex );
			onChange( list.slice() );
		}

		function move( from, to ) {
			if ( to < 0 || to >= list.length || from === to ) {
				return;
			}
			var next = list.slice();
			var item = next.splice( from, 1 )[ 0 ];
			next.splice( to, 0, item );
			commit( next, to );
		}

		function render( focusIndex ) {
			grid.innerHTML = '';
			empty.hidden = list.length > 0;
			list.forEach( function ( item, index ) {
				var li = document.createElement( 'li' );
				li.className = 'leiho-gallery-item';
				li.draggable = true;

				var img = document.createElement( 'img' );
				img.src = item.url || '';
				img.alt = item.alt || item.title || '';
				img.draggable = false;
				li.appendChild( img );

				li.addEventListener( 'dragstart', function ( event ) {
					dragFrom = index;
					li.classList.add( 'is-dragging' );
					if ( event.dataTransfer ) {
						event.dataTransfer.effectAllowed = 'move';
						event.dataTransfer.setData( 'text/plain', String( index ) );
					}
				} );
				li.addEventListener( 'dragend', function () {
					dragFrom = -1;
					li.classList.remove( 'is-dragging' );
				} );
				li.addEventListener( 'dragover', function ( event ) {
					if ( dragFrom > -1 ) {
						event.preventDefault();
						li.classList.add( 'is-drop-target' );
					}
				} );
				li.addEventListener( 'dragleave', function () {
					li.classList.remove( 'is-drop-target' );
				} );
				li.addEventListener( 'drop', function ( event ) {
					event.preventDefault();
					li.classList.remove( 'is-drop-target' );
					if ( dragFrom > -1 ) {
						move( dragFrom, index );
					}
				} );

				var name =
					item.title ||
					/* translators: %d: image position in the gallery. */
					sprintf( __( 'image %d', 'leiho' ), index + 1 );
				var actions = document.createElement( 'span' );
				actions.className = 'leiho-gallery-actions';
				[
					{ key: 'prev', label: '←', title: __( 'Move earlier', 'leiho' ), disabled: 0 === index, run: function () {
						move( index, index - 1 );
					} },
					{ key: 'next', label: '→', title: __( 'Move later', 'leiho' ), disabled: index === list.length - 1, run: function () {
						move( index, index + 1 );
					} },
					{ key: 'remove', label: '×', title: __( 'Remove from gallery', 'leiho' ), disabled: false, run: function () {
						var next = list.slice();
						next.splice( index, 1 );
						commit( next, Math.min( index, next.length - 1 ) );
					} },
				].forEach( function ( action ) {
					var btn = document.createElement( 'button' );
					btn.type = 'button';
					btn.className = 'leiho-repeater-btn';
					btn.textContent = action.label;
					btn.title = action.title;
					btn.setAttribute( 'data-action', action.key );
					/* translators: 1: action (e.g. “Move earlier”), 2: image title. */
					btn.setAttribute( 'aria-label', sprintf( __( '%1$s: %2$s', 'leiho' ), action.title, name ) );
					btn.disabled = action.disabled;
					btn.addEventListener( 'click', action.run );
					actions.appendChild( btn );
				} );
				li.appendChild( actions );
				grid.appendChild( li );
			} );
			// Le focus reste sur l'image déplacée (clavier).
			if ( 'number' === typeof focusIndex && focusIndex > -1 && grid.children[ focusIndex ] ) {
				var keep = grid.children[ focusIndex ].querySelector( 'button:not([disabled])' );
				if ( keep ) {
					keep.focus();
				}
			}
		}

		var add = document.createElement( 'button' );
		add.type = 'button';
		add.className = 'leiho-btn leiho-btn--quiet';
		add.textContent = __( '+ Add photos', 'leiho' );
		add.addEventListener( 'click', function () {
			pickMedia( {
				title: __( 'Add photos', 'leiho' ),
				button: { text: __( 'Add to gallery', 'leiho' ) },
				multiple: 'add',
				library: { type: 'image' },
			} ).then( function ( attachments ) {
				if ( ! attachments || ! attachments.length ) {
					return;
				}
				var next = list.slice();
				attachments.forEach( function ( att ) {
					var known = next.some( function ( item ) {
						return item.id === att.id;
					} );
					if ( ! known ) {
						next.push( galleryItemFromAttachment( att ) );
					}
				} );
				commit( next );
			} );
		} );
		container.appendChild( add );

		render();
		return {
			el: container,
			items: function () {
				return list.slice();
			},
		};
	}

	/** Gestionnaire de photos dans une fenêtre : « Enregistrer » rend la liste. */
	function openGalleryManager( initial, onSave ) {
		var app = window.LeihoApp;
		if ( ! app || ! app.modal ) {
			return;
		}
		var editor = galleryEditor( initial, function () {} );
		var help = document.createElement( 'p' );
		help.className = 'leiho-field-note';
		help.textContent = __( 'Add several photos at once, drag them to change the order. The site lays them out on its own.', 'leiho' );
		var body = document.createElement( 'div' );
		body.appendChild( help );
		body.appendChild( editor.el );
		app.modal( {
			title: __( 'Photo gallery', 'leiho' ),
			body: body,
			wide: true,
			actions: [
				// Retire la galerie du texte (Ctrl+Z la remet).
				{
					label: __( 'Delete the gallery', 'leiho' ),
					danger: true,
					onClick: function ( close ) {
						close();
						onSave( [] );
					},
				},
				{ label: __( 'Cancel', 'leiho' ) },
				{
					label: __( 'Done', 'leiho' ),
					primary: true,
					onClick: function ( close ) {
						close();
						onSave( editor.items() );
					},
				},
			],
		} );
	}

	function escAttr( value ) {
		return String( null == value ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	/** HTML d'une galerie du contenu : le bloc Galerie de WordPress. */
	function galleryHtml( items ) {
		return (
			'<figure class="wp-block-gallery has-nested-images columns-default is-cropped">' +
			items
				.map( function ( item ) {
					return (
						'<figure class="wp-block-image size-large"><img src="' + escAttr( item.preview || item.url ) + '" alt="' + escAttr( item.alt ) +
						'" class="wp-image-' + Number( item.id ) + '" /></figure>'
					);
				} )
				.join( '' ) +
			'</figure>'
		);
	}

	/** Photos d'une galerie du contenu (figure.wp-block-gallery). */
	function galleryItemsFromFigure( figure ) {
		var out = [];
		Array.prototype.forEach.call( figure.querySelectorAll( 'img' ), function ( img ) {
			var match = /\bwp-image-(\d+)\b/.exec( img.getAttribute( 'class' ) || '' );
			if ( ! match ) {
				return;
			}
			var src = img.getAttribute( 'data-mce-src' ) || img.getAttribute( 'src' ) || '';
			out.push( { id: Number( match[ 1 ] ), url: src, preview: src, alt: img.getAttribute( 'alt' ) || '', title: '' } );
		} );
		return out;
	}

	/**
	 * Galeries dans le contenu (TinyMCE) : bouton « Ajouter une galerie » à
	 * côté de « Ajouter un média » (nouvelle galerie, ou la galerie
	 * sélectionnée), clic sur une galerie pour en changer les photos. Une
	 * galerie n'est pas éditable comme du texte.
	 */
	function setupGalleries( ed, changed ) {
		function lock() {
			Array.prototype.forEach.call( ed.dom.select( 'figure.wp-block-gallery' ), function ( figure ) {
				figure.setAttribute( 'contenteditable', 'false' );
			} );
		}
		function edit( figure ) {
			openGalleryManager( galleryItemsFromFigure( figure ), function ( items ) {
				ed.undoManager.transact( function () {
					if ( items.length ) {
						ed.dom.setOuterHTML( figure, galleryHtml( items ) );
					} else {
						ed.dom.remove( figure );
					}
				} );
				lock();
				ed.nodeChanged();
				changed();
			} );
		}
		function create() {
			pickMedia( {
				title: __( 'Add photos', 'leiho' ),
				button: { text: __( 'Create the gallery', 'leiho' ) },
				multiple: 'add',
				library: { type: 'image' },
			} ).then( function ( attachments ) {
				if ( ! attachments || ! attachments.length ) {
					return;
				}
				ed.focus();
				ed.undoManager.transact( function () {
					ed.insertContent( galleryHtml( attachments.map( galleryItemFromAttachment ) ) + '<p></p>' );
				} );
				lock();
				changed();
			} );
		}

		// Même bouton que « Ajouter un média », juste à côté.
		ed.on( 'init', function () {
			var wrap = document.getElementById( 'wp-' + ed.id + '-wrap' ) || ( ed.getContainer() && ed.getContainer().closest( '.wp-editor-wrap' ) );
			var bar = document.getElementById( 'wp-' + ed.id + '-media-buttons' ) || ( wrap && wrap.querySelector( '.wp-media-buttons' ) );
			if ( ! bar || bar.querySelector( '.leiho-insert-gallery' ) ) {
				return;
			}
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'button leiho-insert-gallery';
			var icon = document.createElement( 'span' );
			icon.className = 'wp-media-buttons-icon dashicons dashicons-format-gallery';
			icon.setAttribute( 'aria-hidden', 'true' );
			btn.appendChild( icon );
			btn.appendChild( document.createTextNode( ' ' + __( 'Add a gallery', 'leiho' ) ) );
			btn.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				var current = ed.dom.getParent( ed.selection.getNode(), 'figure.wp-block-gallery' );
				if ( current ) {
					edit( current );
				} else {
					create();
				}
			} );
			bar.appendChild( btn );
		} );
		ed.on( 'click', function ( event ) {
			var figure = ed.dom.getParent( event.target, 'figure.wp-block-gallery' );
			if ( figure ) {
				event.preventDefault();
				edit( figure );
			}
		} );
		ed.on( 'SetContent', lock );
		// Le HTML enregistré ne garde pas le verrou d'édition.
		ed.on( 'PreProcess', function ( event ) {
			Array.prototype.forEach.call( event.node.querySelectorAll( 'figure.wp-block-gallery[contenteditable]' ), function ( figure ) {
				figure.removeAttribute( 'contenteditable' );
			} );
		} );
	}

	function buildLink( ctx, id ) {
		var value = ctx.read();
		if ( ! value || 'object' !== typeof value ) {
			value = { url: 'string' === typeof value ? value : '', title: '', target: '' };
		}

		var box = document.createElement( 'div' );
		box.className = 'leiho-link-field';

		function commit() {
			ctx.write(
				{ url: url.value, title: title.value, target: target.checked ? '_blank' : '' },
				{ label: title.value || url.value }
			);
		}

		var url = document.createElement( 'input' );
		url.type = 'url';
		url.id = id || uid( 'link' );
		url.placeholder = __( 'https://… or /contact', 'leiho' );
		url.value = value.url || '';
		url.addEventListener( 'input', commit );
		url.addEventListener( 'blur', function () {
			var fixed = normalizeUrl( url.value );
			if ( fixed !== url.value ) {
				url.value = fixed;
				commit();
			}
		} );
		box.appendChild( url );

		var titleLabel = document.createElement( 'label' );
		titleLabel.className = 'leiho-subfield-label';
		var titleId = uid( 'link-title' );
		titleLabel.setAttribute( 'for', titleId );
		titleLabel.textContent = __( 'Label', 'leiho' );
		box.appendChild( titleLabel );

		var title = document.createElement( 'input' );
		title.type = 'text';
		title.id = titleId;
		title.value = value.title || '';
		title.addEventListener( 'input', commit );
		box.appendChild( title );

		var targetLabel = document.createElement( 'label' );
		targetLabel.className = 'leiho-toggle';
		var target = document.createElement( 'input' );
		target.type = 'checkbox';
		target.checked = '_blank' === value.target;
		target.addEventListener( 'change', commit );
		targetLabel.appendChild( target );
		targetLabel.appendChild( document.createTextNode( ' ' + __( 'Open in a new tab', 'leiho' ) ) );
		box.appendChild( targetLabel );

		return box;
	}

	function buildMultiSelect( ctx, id ) {
		// Pastilles avec recherche (et création pour les étiquettes) ; le
		// <select multiple> natif reste en secours si LeihoUI manque.
		if ( window.LeihoUI && window.LeihoUI.chips ) {
			var isChoice = 'select' === ctx.def.type;
			var opts = ctx.def.options || {};
			// Ordre des choix : celui du schéma (options_order), sinon celui des clés.
			var keys = Array.isArray( ctx.def.options_order ) ? ctx.def.options_order.map( String ) : Object.keys( opts );
			var wrapChips = document.createElement( 'div' );
			wrapChips.className = 'leiho-multi-field';
			wrapChips.appendChild(
				window.LeihoUI.chips( {
					id: id || uid( 'multi' ),
					label: ctx.def.label,
					create: !! ctx.def.create,
					// L'ordre compte pour une relation (ACF le stocke tel quel) ;
					// pas pour des termes ni des choix multiples.
					sortable: 'relationship' === ctx.def.type,
					placeholder: ctx.def.create ? __( 'Search or add…', 'leiho' ) : __( 'Search…', 'leiho' ),
					options: keys.map( function ( key ) {
						return { value: isChoice ? key : Number( key ), label: opts[ key ] };
					} ),
					value: Array.isArray( ctx.read() )
						? ctx.read().map( function ( v ) {
							return isChoice || 'string' === typeof v && ! /^\d+$/.test( v ) ? v : Number( v );
						} )
						: [],
					onChange: function ( values, items ) {
						if ( isChoice ) {
							ctx.write( values.map( String ) );
							return;
						}
						ctx.write( values, {
							items: items.map( function ( item ) {
								return { id: item.value, label: item.label };
							} ),
						} );
					},
				} )
			);
			if ( ! keys.length && ! ctx.def.create ) {
				var none = document.createElement( 'p' );
				none.className = 'leiho-field-note';
				none.textContent = __( 'No items available.', 'leiho' );
				wrapChips.appendChild( none );
			}
			return wrapChips;
		}

		var box = document.createElement( 'div' );
		box.className = 'leiho-multi-field';

		var select = document.createElement( 'select' );
		select.multiple = true;
		select.size = Math.min( 8, Math.max( 3, Object.keys( ctx.def.options || {} ).length ) );
		select.id = id || uid( 'multi' );

		var current = Array.isArray( ctx.read() ) ? ctx.read().map( String ) : [];

		Object.keys( ctx.def.options || {} ).forEach( function ( key ) {
			var opt = document.createElement( 'option' );
			opt.value = key;
			opt.textContent = ctx.def.options[ key ];
			opt.selected = current.indexOf( key ) !== -1;
			select.appendChild( opt );
		} );

		select.addEventListener( 'change', function () {
			var ids = [];
			var items = [];
			[].forEach.call( select.selectedOptions, function ( opt ) {
				if ( 'select' === ctx.def.type ) {
					ids.push( opt.value );
					return;
				}
				ids.push( Number( opt.value ) );
				items.push( { id: Number( opt.value ), label: opt.textContent } );
			} );
			ctx.write( ids, 'select' === ctx.def.type ? undefined : { items: items } );
		} );

		box.appendChild( select );

		if ( ! Object.keys( ctx.def.options || {} ).length ) {
			var note = document.createElement( 'p' );
			note.className = 'leiho-field-note';
			note.textContent = __( 'No items available.', 'leiho' );
			box.appendChild( note );
		}

		return box;
	}

	/* ------------------------------------------------------------------ *
	 * Enregistrer / Publier
	 * ------------------------------------------------------------------ */

	var ERROR_MESSAGES = {
		required: __( 'This field is required.', 'leiho' ),
		too_long: __( 'Text is too long for this field.', 'leiho' ),
		save_failed: __( 'WordPress refused to save (content is locked or a plugin is blocking it).', 'leiho' ),
		invalid_email: __( 'Invalid email address.', 'leiho' ),
		invalid_number: __( 'Invalid or out-of-range number.', 'leiho' ),
		out_of_range: __( 'Invalid or out-of-range number.', 'leiho' ),
		invalid_choice: __( 'This choice isn’t allowed.', 'leiho' ),
		invalid_attachment: __( 'File not found or not allowed.', 'leiho' ),
		invalid_post: __( 'Linked content not found.', 'leiho' ),
		invalid_term: __( 'Category not found.', 'leiho' ),
		invalid_color: __( 'Invalid color.', 'leiho' ),
		invalid_link: __( 'Invalid link.', 'leiho' ),
		invalid_date: __( 'Invalid date.', 'leiho' ),
		invalid_user: __( 'This person can’t write this type of content.', 'leiho' ),
		markup_not_allowed: __( 'Only an administrator or an editor can put HTML tags in a code field.', 'leiho' ),
		invalid_parent: __( 'This parent isn’t allowed (same type only, and not one of its own sub-entries).', 'leiho' ),
		blocks_protected: __( 'This content uses blocks: edit it in the WordPress editor.', 'leiho' ),
		forbidden: __( 'You aren’t allowed to change this field.', 'leiho' ),
		invalid: __( 'Invalid value.', 'leiho' ),
		invalid_reference: __( 'Linked item not found.', 'leiho' ),
		invalid_group: __( 'Malformed field group: reload the page.', 'leiho' ),
		invalid_rows: __( 'Malformed rows: reload the page.', 'leiho' ),
		too_few_rows: __( 'Not enough rows for this field.', 'leiho' ),
		too_many_rows: __( 'Too many rows for this field.', 'leiho' ),
		too_many_items: __( 'Too many items selected.', 'leiho' ),
		unknown_layout: __( 'Unknown block type: reload the page.', 'leiho' ),
		row_not_found: __( 'This row no longer exists: reload the page.', 'leiho' ),
		unknown_field: __( 'WordPress doesn’t know this field: reload the page.', 'leiho' ),
		unsupported_type: __( 'Leiho doesn’t support this field type.', 'leiho' ),
	};

	function errorMessage( code ) {
		/* translators: %s: technical error code. */
		return ERROR_MESSAGES[ code ] || sprintf( __( 'Value rejected (%s).', 'leiho' ), code );
	}

	/** Erreurs du dernier enregistrement qui concernent ce champ ou ses sous-champs. */
	function errorsFor( postId, path ) {
		var prefix = fieldKey( postId, path );
		return Object.keys( state.fieldErrors )
			.filter( function ( key ) {
				return key === prefix || 0 === key.indexOf( prefix + '.' );
			} )
			.map( function ( key ) {
				var sub = key.slice( prefix.length + 1 );
				var message = errorMessage( state.fieldErrors[ key ] );
				if ( ! sub ) {
					return message;
				}
				var where = sub
					.split( '.' )
					.map( function ( part ) {
						return /^\d+$/.test( part ) ? '#' + ( Number( part ) + 1 ) : part;
					} )
					.join( ' › ' );
				/* translators: 1: location of the sub-field (e.g. “#2 › title”), 2: error message. */
				return sprintf( __( '%1$s: %2$s', 'leiho' ), where, message );
			} );
	}

	/** Libellé lisible d'un chemin en erreur, pour le toast. */
	function errorLabel( postId, path ) {
		var root = path.split( '.' )[ 0 ];
		var field = state.fields[ fieldKey( postId, root ) ];
		return field ? field.label : root;
	}

	function onConflict( postId, err ) {
		var fresh = err && err.data && err.data.schema;
		toast( __( 'This content was changed elsewhere: your changes were not saved.', 'leiho' ), true );
		if ( ! window.confirm( __( 'This content was changed elsewhere since you opened it.\n\nLoad the latest version? Your unsaved changes will be lost.', 'leiho' ) ) ) {
			return;
		}
		if ( fresh ) {
			indexSchema( fresh, { global: state.schemas[ postId ] && state.schemas[ postId ]._global } );
		}
		delete state.dirtyByPost[ postId ];
		state.structuralDirty = {};
		state.structureStale = false;
		clearDraft( postId );
		resetHistory();
		renderInspector();
		renderStructure();
		if ( state.post ) {
			loadFrame( postFrameUrl() );
		}
		setButtons();
	}

	function save() {
		if ( ! isDirty() || ! state.post ) {
			return Promise.resolve( false );
		}

		state.saving = true;
		setButtons();
		els.save.textContent = __( 'Saving…', 'leiho' );

		var postIds = Object.keys( state.dirtyByPost ).filter( function ( postId ) {
			return Object.keys( state.dirtyByPost[ postId ] ).length > 0;
		} );

		// Reload nécessaire ? (champ refresh-après-save ou structure modifiée.)
		var needsReload =
			state.structureStale ||
			postIds.some( function ( postId ) {
				return Object.keys( state.dirtyByPost[ postId ] ).some( function ( path ) {
					var known = state.knownFields[ fieldKey( postId, path ) ];
					return ( known && known.refresh ) || state.structuralDirty[ fieldKey( postId, path ) ];
				} );
			} );

		var totalErrors = 0;
		var totalSaved = 0;
		var errorLabels = [];
		var conflicted = false;

		return Promise.all(
			postIds.map( function ( postId ) {
				var schema = state.schemas[ postId ];
				return apiFetch( {
					path: '/leiho/v1/save/' + postId,
					method: 'POST',
					data: {
						values: Object.assign( {}, state.dirtyByPost[ postId ] ),
						revision: schema ? schema.revision : '',
					},
				} )
					.then( function ( response ) {
						var errors = response.errors || {};
						var errorPaths = Object.keys( errors );
						totalErrors += errorPaths.length;
						totalSaved += ( response.saved || [] ).length;

						( response.saved || [] ).forEach( function ( path ) {
							delete state.dirtyByPost[ postId ][ path ];
						} );

						( response.saved || [] ).forEach( function ( path ) {
							delete state.fieldErrors[ fieldKey( postId, path ) ];
						} );
						errorPaths.forEach( function ( path ) {
							state.fieldErrors[ fieldKey( postId, path ) ] = errors[ path ];
							var label = sprintf(
								/* translators: 1: field name, 2: error message. */
								__( '%1$s (%2$s)', 'leiho' ),
								errorLabel( postId, path ),
								errorMessage( errors[ path ] ).replace( /\.$/, '' ).toLowerCase()
							);
							if ( errorLabels.indexOf( label ) === -1 ) {
								errorLabels.push( label );
							}
						} );

						if ( response.schema ) {
							indexSchema( response.schema, {
								global: state.schemas[ postId ] && state.schemas[ postId ]._global,
							} );
						}
					} )
					.catch( function ( err ) {
						if ( err && 'leiho_conflict' === err.code ) {
							conflicted = true;
							onConflict( postId, err );
							return;
						}
						throw err;
					} );
			} )
		)
			.then( function () {
				if ( conflicted ) {
					return false;
				}

				state.structuralDirty = {};
				Object.keys( state.dirtyByPost ).forEach( function ( postId ) {
					if ( ! Object.keys( state.dirtyByPost[ postId ] ).length ) {
						delete state.dirtyByPost[ postId ];
					}
				} );

				if ( ! isDirty() ) {
					clearDraft( state.post.id );
				}
				if ( totalSaved > 0 ) {
					emitChanged( state.post );
				}

				if ( FORM ) {
					state.structureStale = false;
				} else if ( needsReload ) {
					state.structureStale = false;
					loadFrame( postFrameUrl() );
				} else {
					hydrateFrame();
				}

				renderInspector();
				renderStructure();

				if ( totalErrors ) {
					toast(
						sprintf(
							/* translators: 1: number of fields not saved, 2: list of the fields and their errors. */
							_n( '%1$d field wasn’t saved: %2$s.', '%1$d fields weren’t saved: %2$s.', totalErrors, 'leiho' ),
							totalErrors,
							errorLabels.join( ', ' )
						),
						true
					);
				} else if ( cfg.liveMode ) {
					toast( __( 'Saved: it’s live.', 'leiho' ) );
				} else if ( AUTO ) {
					toast( __( 'Saved. It will be published automatically.', 'leiho' ) );
				} else {
					toast( __( 'Saved. Click “Publish” to put it live.', 'leiho' ) );
				}
				if ( els.historyList && ! els.historyList.hidden ) {
					renderHistory();
				}
				// Chaque enregistrement repousse la publication automatique : le
				// client qui enchaîne les retouches n'en déclenche qu'une.
				if ( AUTO && totalSaved > 0 && ! state.publishing ) {
					armAutoPublish( AUTO.delay );
				}
				return true;
			} )
			.catch( function ( err ) {
				toast( ( err && err.message ) || __( 'Saving failed.', 'leiho' ), true );
				return Promise.reject( err );
			} )
			.finally( function () {
				state.saving = false;
				els.save.textContent = __( 'Save', 'leiho' );
				setButtons();
			} );
	}

	/* ------------------------------------------------------------------ *
	 * Historique de la page (journal serveur)
	 * ------------------------------------------------------------------ */

	function renderHistory() {
		if ( ! els.historyList || ! state.post ) {
			return;
		}
		var postId = state.post.id;
		els.historyList.innerHTML = '';
		var loading = document.createElement( 'p' );
		loading.className = 'leiho-tree-hint';
		loading.textContent = __( 'Loading…', 'leiho' );
		els.historyList.appendChild( loading );

		apiFetch( { path: '/leiho/v1/activity?post=' + postId } )
			.then( function ( items ) {
				if ( ! state.post || state.post.id !== postId ) {
					return;
				}
				els.historyList.innerHTML = '';
				if ( ! items.length ) {
					var empty = document.createElement( 'p' );
					empty.className = 'leiho-tree-hint';
					empty.textContent = __( 'No changes saved on this page yet.', 'leiho' );
					els.historyList.appendChild( empty );
					return;
				}
				var list = document.createElement( 'ol' );
				list.className = 'leiho-timeline';
				items.forEach( function ( item ) {
					list.appendChild( renderHistoryItem( item ) );
				} );
				els.historyList.appendChild( list );
			} )
			.catch( function () {
				loading.textContent = __( 'Couldn’t load the history.', 'leiho' );
			} );
	}

	function renderHistoryItem( item ) {
		var li = document.createElement( 'li' );
		li.className = 'leiho-timeline-item';

		var head = document.createElement( 'button' );
		head.type = 'button';
		head.className = 'leiho-timeline-field';
		head.textContent = item.label;
		head.title = __( 'Show this field', 'leiho' );
		head.addEventListener( 'click', function () {
			onFieldFocusFromFrame( String( state.post.id ), item.path );
			postToFrame( { type: 'focusField', postId: String( state.post.id ), path: item.path } );
		} );
		li.appendChild( head );

		var meta = document.createElement( 'span' );
		meta.className = 'leiho-timeline-meta';
		meta.textContent = ( item.user || __( 'Unknown user', 'leiho' ) ) + ' · ' + relativeTime( item.when );
		li.appendChild( meta );

		// Action d'IA : le libellé de l'action, sans avant / après.
		if ( 'ai' === item.type ) {
			var action = document.createElement( 'span' );
			action.className = 'leiho-timeline-ai';
			action.appendChild( icon( 'sparkle', 13 ) );
			action.appendChild( document.createTextNode( ' ' + ( item.action || __( 'AI', 'leiho' ) ) ) );
			li.appendChild( action );
			return li;
		}

		var change = document.createElement( 'span' );
		change.className = 'leiho-timeline-change';
		var before = document.createElement( 'del' );
		before.textContent = shortValue( item.old, item.type ) || __( 'empty', 'leiho' );
		var after = document.createElement( 'ins' );
		after.textContent = shortValue( item.new, item.type ) || __( 'empty', 'leiho' );
		change.appendChild( before );
		change.appendChild( after );
		li.appendChild( change );

		return li;
	}

	function shortValue( value, type ) {
		if ( ! value ) {
			return '';
		}
		if ( 'image' === type || 'file' === type ) {
			/* translators: %s: media library ID of the image or file. */
			return sprintf( __( 'Image #%s', 'leiho' ), value );
		}
		if ( 'true_false' === type ) {
			return '1' === value ? __( 'Yes', 'leiho' ) : __( 'No', 'leiho' );
		}
		var text = value;
		if ( '[' === value.charAt( 0 ) ) {
			try {
				var list = JSON.parse( value );
				/* translators: %d: number of items. */
				return sprintf( _n( '%d item', '%d items', list.length, 'leiho' ), list.length );
			} catch ( e ) {
				/* texte brut */
			}
		}
		if ( '{' === value.charAt( 0 ) ) {
			try {
				var obj = JSON.parse( value );
				text = obj.title || obj.url || value;
			} catch ( e ) {
				/* texte brut */
			}
		}
		// Seul un texte riche est du HTML : un texte brut (« x<1 », « &amp; »)
		// s'affiche tel quel, toujours par textContent.
		if ( 'wysiwyg' === type ) {
			text = htmlText( text );
		}
		text = String( text ).replace( /\s+/g, ' ' ).trim();
		return text.length > 80 ? text.slice( 0, 77 ) + '…' : text;
	}

	function relativeTime( iso ) {
		var then = new Date( iso ).getTime();
		if ( ! then ) {
			return '';
		}
		var minutes = Math.round( ( Date.now() - then ) / 60000 );
		if ( minutes < 1 ) {
			return __( 'just now', 'leiho' );
		}
		if ( minutes < 60 ) {
			/* translators: %d: number of minutes. */
			return sprintf( _n( '%d minute ago', '%d minutes ago', minutes, 'leiho' ), minutes );
		}
		var hours = Math.round( minutes / 60 );
		if ( hours < 24 ) {
			/* translators: %d: number of hours. */
			return sprintf( _n( '%d hour ago', '%d hours ago', hours, 'leiho' ), hours );
		}
		var days = Math.round( hours / 24 );
		if ( days < 2 ) {
			return __( 'yesterday', 'leiho' );
		}
		/* translators: %d: number of days. */
		return sprintf( _n( '%d day ago', '%d days ago', days, 'leiho' ), days );
	}

	function publish() {
		els.publish.disabled = true;
		state.publishing = true;
		// Publication manuelle : elle emporte aussi les changements en attente.
		disarmAutoPublish();

		var maybeSave = isDirty() ? save() : Promise.resolve( true );

		maybeSave
			.then( function ( ok ) {
				if ( false === ok ) {
					return null; // Conflit : on ne déploie pas un état incertain.
				}
				return apiFetch( { path: '/leiho/v1/deploy', method: 'POST' } );
			} )
			.then( function ( record ) {
				if ( ! record ) {
					// Conflit au save : la publication automatique reste en attente.
					if ( AUTO ) {
						armAutoPublish( AUTO.delay );
					}
					return;
				}
				state.deployId = record.deploy_id;
				showDeployBanner( record );
				if ( cfg.driverSupportsStatus ) {
					pollDeploy();
				}
			} )
			.catch( function ( err ) {
				toast( ( err && err.message ) || __( 'Couldn’t start the deployment.', 'leiho' ), true );
				// Rien n'est parti : la publication automatique reprend la main
				// (le serveur répond « rien à publier » s'il n'y a rien en attente).
				if ( AUTO ) {
					armAutoPublish( AUTO.delay );
				}
			} )
			.finally( function () {
				state.publishing = false;
				setButtons();
			} );
	}

	function showDeployBanner( record ) {
		var banner = els.banner;
		banner.hidden = false;
		banner.className = 'leiho-deploy-banner leiho-deploy-' + record.status;
		banner.setAttribute( 'aria-live', 'polite' );
		banner.removeAttribute( 'title' );

		var text;
		switch ( record.status ) {
			case 'pending':
			case 'building':
				text = __( 'Building…', 'leiho' );
				break;
			case 'triggered':
				/* translators: %d: estimated number of minutes before the site is live. */
				text = sprintf( __( 'Deployment triggered — live in ~%d min', 'leiho' ), record.eta || 3 );
				setTimeout( function () {
					if ( ! banner.hidden && banner.classList.contains( 'leiho-deploy-triggered' ) ) {
						banner.textContent = __( 'The site should be live now.', 'leiho' );
						setTimeout( hideBanner, 30000 );
					}
				}, ( record.eta || 3 ) * 60000 );
				break;
			case 'success':
				text = __( 'Live ✓', 'leiho' );
				setTimeout( hideBanner, 15000 );
				break;
			case 'error':
				// Mode simplifié : pas le message technique du service (build, Coolify…).
				text = cfg.simple
					? __( 'Publishing failed. The site still shows the previous version; the person who manages it can see why.', 'leiho' )
					: record.message
					? /* translators: %s: error message from the deployment service. */
					  sprintf( __( 'Deployment failed — %s', 'leiho' ), record.message )
					: __( 'Deployment failed', 'leiho' );
				break;
			default:
				text = record.status;
		}

		banner.textContent = text;

		if ( record.run_url && ! cfg.simple && ( 'error' === record.status || 'building' === record.status ) ) {
			var link = document.createElement( 'a' );
			link.href = record.run_url;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = ' ' + __( 'Logs', 'leiho' );
			banner.appendChild( link );
		}
	}

	function hideBanner() {
		// Un compte à rebours a pris la place d'un ancien statut : on le garde.
		if ( state.auto.pending && els.banner.classList.contains( 'leiho-deploy-scheduled' ) ) {
			return;
		}
		els.banner.hidden = true;
	}

	/* ------------------------------------------------------------------ *
	 * Publication automatique
	 *
	 * Le serveur publie seul (heartbeat, cron) ; l'éditeur, qui sait quand le
	 * client arrête de modifier, publie plus tôt et plus sûrement : minuterie
	 * relancée à chaque enregistrement, et envoi immédiat quand l'onglet se
	 * ferme ou passe en arrière-plan. Le serveur ne publie qu'une fois.
	 * ------------------------------------------------------------------ */

	function armAutoPublish( seconds ) {
		var auto = state.auto;
		clearTimeout( auto.timer );
		auto.pending = true;
		auto.beaconSent = false;
		auto.armedAt = Date.now();
		auto.dueAt = Date.now() + Math.max( 1, seconds ) * 1000;
		auto.timer = setTimeout( autoPublishNow, Math.max( 1, seconds ) * 1000 );
		if ( ! auto.ticker ) {
			auto.ticker = setInterval( renderCountdown, 1000 );
		}
		renderCountdown();
	}

	function disarmAutoPublish() {
		var auto = state.auto;
		clearTimeout( auto.timer );
		clearInterval( auto.ticker );
		auto.timer = null;
		auto.ticker = null;
		auto.pending = false;
		if ( els.banner.classList.contains( 'leiho-deploy-scheduled' ) ) {
			els.banner.hidden = true;
		}
	}

	function renderCountdown() {
		var banner = els.banner;
		// Un build suivi en direct garde la bannière : son statut compte plus.
		if (
			! state.auto.pending ||
			banner.classList.contains( 'leiho-deploy-pending' ) ||
			banner.classList.contains( 'leiho-deploy-building' )
		) {
			return;
		}
		var seconds = Math.max( 0, Math.ceil( ( state.auto.dueAt - Date.now() ) / 1000 ) );
		banner.hidden = false;
		banner.className = 'leiho-deploy-banner leiho-deploy-scheduled';
		banner.removeAttribute( 'aria-live' ); // Pas d'annonce à chaque seconde.
		banner.textContent = seconds > 0
			? /* translators: %d: number of seconds before automatic publishing. */
			  sprintf( __( 'Publishing in %d s', 'leiho' ), seconds )
			: __( 'Publishing…', 'leiho' );
		banner.title = __( 'Your saved changes go live automatically. Click “Publish” to do it now.', 'leiho' );
	}

	function autoPublishNow() {
		state.auto.timer = null;
		if ( ! state.auto.pending ) {
			return;
		}
		// Le client modifie encore : on attend qu'il ait fini.
		if ( state.saving || state.publishing || isDirty() ) {
			armAutoPublish( AUTO.delay );
			return;
		}
		state.auto.dueAt = Date.now();
		renderCountdown();
		flushRequest();
	}

	/**
	 * Demande au serveur de publier ce qui attend (ou, si un autre
	 * déclencheur l'a déjà fait, le statut de ce déploiement).
	 */
	function flushRequest() {
		return apiFetch( { path: '/leiho/v1/deploy/flush', method: 'POST' } )
			.then( onFlushResult )
			.catch( function ( err ) {
				disarmAutoPublish();
				showDeployBanner( {
					status: 'error',
					message: ( err && err.message ) || __( 'Couldn’t start the deployment.', 'leiho' ),
				} );
			} );
	}

	function onFlushResult( body ) {
		if ( 'pending' === body.state ) {
			// Save en cours, build déjà lancé, délai entre deux déploiements :
			// on retente plus tard, le serveur garde la publication en attente.
			armAutoPublish( body.retry_in || 15 );
			return;
		}
		disarmAutoPublish();
		var record = body.deploy;
		if ( ! record ) {
			return;
		}
		state.deployId = record.deploy_id;
		showDeployBanner( record );
		if ( cfg.driverSupportsStatus && ( 'pending' === record.status || 'building' === record.status ) ) {
			pollDeploy();
		}
	}

	/**
	 * L'onglet se ferme ou passe en arrière-plan avec une publication en
	 * attente : on l'envoie tout de suite. sendBeacon survit à la fermeture
	 * de la page mais ne pose pas d'en-tête : le nonce REST part dans le corps
	 * (_wpnonce), que WordPress accepte aussi.
	 */
	function flushOnLeave() {
		if ( ! state.auto.pending || state.saving ) {
			return;
		}
		var nonce = ( apiFetch.nonceMiddleware && apiFetch.nonceMiddleware.nonce ) || AUTO.nonce;
		var body = new URLSearchParams( { _wpnonce: nonce } );
		var sent = false;
		try {
			sent = !! ( navigator.sendBeacon && navigator.sendBeacon( AUTO.flushUrl, body ) );
		} catch ( e ) {
			sent = false;
		}
		if ( ! sent && window.fetch ) {
			window.fetch( AUTO.flushUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } ).catch( function () {} );
		}
		disarmAutoPublish();
		state.auto.beaconSent = true;
	}

	if ( AUTO ) {
		window.addEventListener( 'pagehide', flushOnLeave );
		document.addEventListener( 'visibilitychange', function () {
			if ( 'hidden' === document.visibilityState ) {
				flushOnLeave();
			} else if ( state.auto.beaconSent ) {
				// De retour : on affiche le statut de la publication partie en notre absence.
				state.auto.beaconSent = false;
				flushRequest();
			}
		} );

		// Heartbeat de wp-admin : le serveur a peut-être publié sans nous
		// (heartbeat, cron, autre onglet). Il renouvelle aussi le nonce REST.
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'heartbeat-tick', function ( event, data ) {
				if ( data && data.rest_nonce ) {
					AUTO.nonce = data.rest_nonce;
				}
				var info = data && data.leiho_autopublish;
				if ( ! info ) {
					return;
				}
				if ( ! info.pending && state.auto.pending && Date.now() - state.auto.armedAt > 10000 ) {
					flushRequest();
				} else if ( info.pending && ! state.auto.pending && ! state.publishing ) {
					armAutoPublish( info.due_in || AUTO.delay );
				}
			} );
		}
	}

	function pollDeploy() {
		clearTimeout( state.deployPollTimer );
		if ( ! state.deployId ) {
			return;
		}
		state.deployPollTimer = setTimeout( function () {
			apiFetch( { path: '/leiho/v1/deploy/' + state.deployId } )
				.then( function ( record ) {
					showDeployBanner( record );
					if ( 'pending' === record.status || 'building' === record.status ) {
						pollDeploy();
					} else {
						state.deployId = '';
					}
				} )
				.catch( function () {
					pollDeploy();
				} );
		}, 5000 );
	}

	/* ------------------------------------------------------------------ *
	 * Wiring
	 * ------------------------------------------------------------------ */

	els.save.addEventListener( 'click', save );
	els.publish.addEventListener( 'click', publish );

	if ( els.undo ) {
		els.undo.addEventListener( 'click', undo );
	}
	if ( els.redo ) {
		els.redo.addEventListener( 'click', redo );
	}

	document.addEventListener( 'keydown', function ( event ) {
		var mod = event.metaKey || event.ctrlKey;
		if ( ! mod ) {
			return;
		}
		// Collections : raccourcis inactifs pendant l'édition des champs du schéma.
		if ( FORM && els.root.classList.contains( 'is-fields' ) ) {
			return;
		}
		var key = event.key.toLowerCase();
		if ( 's' === key ) {
			event.preventDefault();
			save();
		} else if ( 'z' === key && ! event.shiftKey ) {
			// Dans un champ de saisie, on laisse l'undo natif du navigateur.
			if ( isTextEntry( event.target ) ) {
				return;
			}
			event.preventDefault();
			undo();
		} else if ( ( 'z' === key && event.shiftKey ) || 'y' === key ) {
			if ( isTextEntry( event.target ) ) {
				return;
			}
			event.preventDefault();
			redo();
		}
	} );

	function isTextEntry( el ) {
		if ( ! el ) {
			return false;
		}
		var tag = el.tagName;
		return 'INPUT' === tag || 'TEXTAREA' === tag || el.isContentEditable;
	}

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( isDirty() ) {
			writeDraft();
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	document.querySelectorAll( '.leiho-vw' ).forEach( function ( btn ) {
		btn.setAttribute( 'aria-pressed', btn.classList.contains( 'active' ) ? 'true' : 'false' );
		btn.addEventListener( 'click', function () {
			document.querySelectorAll( '.leiho-vw' ).forEach( function ( b ) {
				b.classList.remove( 'active' );
				b.setAttribute( 'aria-pressed', 'false' );
			} );
			btn.classList.add( 'active' );
			btn.setAttribute( 'aria-pressed', 'true' );
			var width = Number( btn.dataset.width || 0 );
			els.frameWrap.style.maxWidth = width ? width + 28 + 'px' : '';
			els.frameWrap.classList.toggle( 'leiho-frame-device', !! width );
			els.frameWrap.classList.toggle( 'leiho-frame-phone', width > 0 && width < 500 );
		} );
	} );

	/* ------------------------------------------------------------------ *
	 * Plein écran + thème clair/sombre
	 * ------------------------------------------------------------------ */

	document.documentElement.classList.add( 'leiho-fullscreen' );

	function applyTheme( theme ) {
		els.root.dataset.theme = theme;
		var app = document.getElementById( 'leiho-app' );
		if ( app ) {
			app.dataset.theme = theme; // Coque de l'application autour de l'éditeur.
		}
		if ( els.theme ) {
			els.theme.innerHTML = '';
			els.theme.appendChild( icon( 'dark' === theme ? 'sun' : 'moon', 16 ) );
			els.theme.setAttribute( 'aria-pressed', 'dark' === theme ? 'true' : 'false' );
			els.theme.setAttribute(
				'aria-label',
				'dark' === theme ? __( 'Switch to light theme', 'leiho' ) : __( 'Switch to dark theme', 'leiho' )
			);
		}
	}

	// Sombre par défaut ; PHP a déjà posé le thème enregistré au premier rendu.
	var themeApi = window.LeihoUI && window.LeihoUI.theme;
	var storedTheme = themeApi ? themeApi.current() : null;
	if ( ! themeApi ) {
		try {
			// okno-theme : nom de la clé avant le renommage en Leiho.
			storedTheme = window.localStorage.getItem( 'leiho-theme' ) || window.localStorage.getItem( 'okno-theme' );
		} catch ( e ) { /* stockage indisponible : thème sombre. */ }
	}

	applyTheme( 'light' === storedTheme ? 'light' : 'dark' );

	if ( els.theme ) {
		els.theme.addEventListener( 'click', function () {
			var next = 'dark' === els.root.dataset.theme ? 'light' : 'dark';
			if ( themeApi ) {
				themeApi.save( next );
			} else {
				try {
					window.localStorage.setItem( 'leiho-theme', next );
				} catch ( e ) { /* tant pis, non persisté. */ }
			}
			applyTheme( next );
		} );
	}

	if ( els.historyToggle ) {
		els.historyToggle.addEventListener( 'click', function () {
			toggleHistory( ! els.root.classList.contains( 'is-history-open' ) );
		} );
	}

	setButtons();
	renderInspector();
	renderEntryLinks();
	if ( FORM ) {
		// L'entrée est ouverte par la vue Collections (app-content.js).
		els.title.textContent = '';
		window.LeihoEditor = {
			/** Ouvre une entrée (objet de /posts) ; les changements non enregistrés sont perdus. */
			open: function ( post ) {
				return openPost( post ) || Promise.resolve();
			},
			/** Ouvre une entrée par son id. */
			openId: function ( id ) {
				return apiFetch( { path: '/leiho/v1/posts/' + id } ).then( function ( post ) {
					return openPost( post ).then( function () {
						return post;
					} );
				} );
			},
			close: closePost,
			current: function () {
				return state.post;
			},
			isDirty: isDirty,
			/** Abandonne les changements de l'entrée ouverte (brouillon local compris). */
			discard: function () {
				if ( state.post ) {
					clearTimeout( state.draftTimer );
					clearDraft( state.post.id );
				}
				state.dirtyByPost = {};
				state.structuralDirty = {};
				setButtons();
			},
			/** Titre et statut frais de l'entrée ouverte (liste rechargée). */
			refresh: function ( fresh ) {
				if ( ! state.post || ! fresh || fresh.id !== state.post.id ) {
					return;
				}
				[ 'title', 'status', 'preview_url', 'front_url', 'modified' ].forEach( function ( key ) {
					if ( undefined !== fresh[ key ] ) {
						state.post[ key ] = fresh[ key ];
					}
				} );
				els.title.textContent = state.post.title || '';
				if ( ! els.status.disabled ) {
					renderStatus();
				}
				renderEntryLinks();
			},
			/** Recharge l'entrée ouverte (schéma modifié dans le constructeur). */
			reload: function () {
				return state.post ? openPost( state.post ) : Promise.resolve();
			},
		};
	} else {
		loadPosts();
	}

	if ( state.deployId && cfg.driverSupportsStatus ) {
		pollDeploy();
	}

	// Changements enregistrés avant l'ouverture (autre onglet, wp-admin) :
	// la publication automatique reprend où elle en était.
	if ( AUTO && AUTO.pending ) {
		armAutoPublish( AUTO.dueIn );
	}
} )();
