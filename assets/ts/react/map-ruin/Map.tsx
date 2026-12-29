import * as React from "react";
import {Layer, Rect, Stage, Image} from "react-konva";
import {createContext, RefObject, useContext, useEffect, useRef, useState} from "react";
import {AssetResponse, ExplorationTileset, ZoneResponse} from "./api";
import {Globals} from "./Wrapper";
import {LayerUI} from "./MapUILayer";
import {MapScaler} from "./scaler";
import {MapBackdropLayer, MapLayerShift} from "./MapBackdropLayer";
import {MapActorPlayerLayer, MapActorZombiesLayer} from "./MapActorLayer";
import {MapFOWLayer} from "./MapFOWLayer";
import {Global} from "../../defaults";
import {useSignal} from "../../v2/client-modules/Signal";
import {useWebGL} from "../konva-utils";
import {LayerGlitches} from "./MapGlitchLayer";

declare var $: Global;

interface MapSetup {
    h: number,
    w: number,
}

interface MapProperties {
    theme: string,
    etag: string,
    reload: string
}

export const ScaleHelper = createContext<{ scaler: MapScaler, ref: RefObject<MapScaler> }>(null);

export const AssetHelper = createContext<{ theme: AssetResponse, images: {[key: string]: HTMLImageElement}}>(null)

export const MapCore = (props: {setup: MapSetup, properties: MapProperties}) => {
    const globals = useContext(Globals);

    const moveLock = useRef(false);
    const progressing = useRef(false);
    const enterButton = useRef<HTMLButtonElement>(null);
    const stages = useRef<HTMLDivElement>(null);

    const scaler = useRef<MapScaler>( new MapScaler(props.setup.w, props.setup.h) );
    const [etag, setEtag] = useState<number>(0);

    const [currentZone, setCurrentZone] = useState<ZoneResponse>();
    const [nextZone, setNextZone] = useState<{r: ZoneResponse, s: MapLayerShift}>();

    const imageCache = useRef<{[key: string]: HTMLImageElement}>({});
    const [themeAssets, setThemeAssets] = useState<AssetResponse>();
    const [themeImages, setThemeImages] = useState<{[key: string]: HTMLImageElement}>();
    const [missingImages, setMissingImages] = useState<number>(-1);
    const [totalImages, setTotalImages] = useState<number>(-1);

    const ready = currentZone && themeImages && themeAssets && missingImages === 0;
    const fxDisabled = document.body.classList.contains('no-fx');

    const v = Math.ceil( props.setup.w * window.devicePixelRatio * 0.01 );
    const webGlEnabled = useWebGL(
        Array.from(stages.current?.querySelectorAll('.canvas.c2d canvas') ?? []),
        (!fxDisabled && ready) ? stages.current?.querySelector('canvas.canvas.webgl') : null,
        // language=GLSL
        `
        void main() {
            // Decode glitch texture
            vec3 glitch = texture2D(u_image_3, v_texCoord).xyz * texture2D(u_image_3, v_texCoord).a;
            glitch = vec3(
                glitch.x <= 0.5 ? glitch.x : -(1.0 - glitch.x),
                glitch.y <= 0.5 ? glitch.y : -(1.0 - glitch.y),
                glitch.z <= 0.5 ? glitch.z : -(1.0 - glitch.z)
            ) * 2.0;

            // Get background tile set color
            vec4 bg = texture2D(u_image_1, v_texCoord + vec2(-0.05, 0) * glitch.y);

            // Create a blurred version of the bg tile set color
            vec2 screen_frac = vec2(${1.0 / (props.setup.w * window.devicePixelRatio)},${1.0 / (props.setup.h * window.devicePixelRatio)});
            vec4 bgBlurred = vec4(0);
            for (int x = -${v}; x <= ${v}; x++)
                for (int y = -${v}; y <= ${v}; y++)
                bgBlurred += texture2D(u_image_1, v_texCoord + screen_frac * vec2(x,y) + vec2(-0.05, 0) * glitch.y);
            bgBlurred /= pow( float(2*${v}+1), 2.0 );

            // Merge bg and blurred bg together
            float circle = length( v_texCoord - vec2(0.5) );
            vec4 bgColor = bgBlurred * circle + bg * (1.0 - circle);

            // Get ui color
            vec4 ui = texture2D(u_image_2, v_texCoord + vec2(0.1, 0) * glitch.x);

            // Compose final color
            gl_FragColor = ui * ui.a + bgColor * (1.0 - ui.a);
        }
        `
    )

    useEffect(() => {
        let cancelled = false;

        // Try again if an image can not be loaded. If it still fails, use an empty image, as a broken one can not be drawn
        const loadImage = (src: string, attempts: number = 3) => {
            const loaded = (image: HTMLImageElement) => {
                if (cancelled) return;
                imageCache.current[src] = image;
                setMissingImages( s=> s - 1);
            }

            const image = document.createElement('img');
            image.onload = () => loaded(image);
            image.onerror = () => {
                if (cancelled) return;
                if (attempts > 0) window.setTimeout(() => loadImage(src, attempts - 1), 1000);
                else {
                    console.error(`Could not load image '${src}'.`);
                    const empty = document.createElement('canvas');
                    empty.width = empty.height = 1;
                    loaded(empty as unknown as HTMLImageElement);
                }
            }
            image.src = src;
        }

        globals.api.assets(props.properties.theme).then(a => {
            if (cancelled) return;
            setThemeAssets(a);
            const sources = [a.fog[0], a.fog[1]];
            [
                ...Object.values(a.tiles),
                ...Object.values(a.ui),
                ...Object.values(a.actors),
            ].forEach( src => sources.push(src) );
            Object.values(a.doors).forEach( s => Object.values(s).forEach( d => sources.push(d.i) ) );
            Object.values(a.decals).forEach( s => sources.push(s.i) );

            setMissingImages( sources.length );
            setTotalImages( sources.length );

            sources.forEach( src => loadImage(src) );
        });

        return () => {
            cancelled = true;
            imageCache.current = {};
            setThemeAssets(null);
            setMissingImages(-1);
            setTotalImages(-1);
        }
    }, [props.properties.theme]);

    useEffect(() => {
        if (missingImages === 0) {
            setThemeImages(imageCache.current);
            return () => setThemeImages(null);
        }
    }, [missingImages]);

    useEffect(() => {
        scaler.current.update(props.setup.w, props.setup.h);
        setEtag(e => e+1);
    }, [props.setup.w, props.setup.h]);

    useEffect(() => {
        if (!progressing.current) {
            globals.api.zone().then(z => setCurrentZone((prev) => {
                if (!prev) return z;
                else if ( z.status.shifted !== prev.status.shifted || z.status.floor !== prev.status.floor ) {
                    updateZone(z, 0, 0, z.status.floor - prev.status.floor, false);
                    return prev;
                } else return z;
            }));
        }
        progressing.current = false;
    }, [props.properties.etag]);

    useEffect(() => {
        enterButton.current = document.querySelector<HTMLButtonElement>('#enter_button');
        if (enterButton.current && enterButton.current.disabled && !enterButton.current.dataset.disabled) {
            enterButton.current.removeAttribute('disabled');
        }
    }, [currentZone]);

    const updateZone = (r: ZoneResponse, dx: number = 0, dy: number = 0, dz: number = 0, chain = true) => {
        return new Promise<void>( (resolve) => {
            setNextZone( { r, s: { dx, dy, dz, tileset: r.tileset, shifted: r.status.shifted } } )
            if (!chain) return resolve();
            if (
                r.status.zombies.active > 0 || r.tileset.door || r.tileset.tile < 0 ||
                currentZone.status.zombies.active > 0 || currentZone.tileset.door || currentZone.tileset.tile < 0
            ) {
                progressing.current = true;
                $.ajax.load(null, props.properties.reload, false, undefined, () => resolve() );
            }
            else {
                document
                    .querySelectorAll('hordes-inventory[data-inventory-b-type="desert"]')
                    .forEach( e => (e as HTMLElement).dataset.inventoryBId = `${r.status.floor}` );
                resolve();
            }
        });
    }

    // If a movement fails, the server may have executed it anyway (e.g. the response got lost). Show the actual position then
    const resync = () => globals.api.zone(true).then(z => {
        if (z.status.rid !== currentZone.status.rid || z.status.shifted !== currentZone.status.shifted)
            $.ajax.load(null, props.properties.reload, false);
    }).catch(() => {});

    const shift = () => {
        if (progressing.current|| !currentZone.tileset.door || (!currentZone.status.shifted && currentZone.status.move === null)) return;
        progressing.current = true;

        if (currentZone.tileset.door.l != 0) {
            enterButton.current = document.querySelector<HTMLButtonElement>('#enter_button');
            enterButton.current?.setAttribute('disabled', 'true');
            globals.api.move(currentZone.status.rid, 0, 0, currentZone.tileset.door.l)
                .then( (r) => {
                    updateZone(r, 0, 0, currentZone.tileset.door.l)
                        .then(() => {
                            enterButton.current = document.querySelector<HTMLButtonElement>('#enter_button');
                            enterButton.current?.setAttribute('disabled', 'true');
                        });
                })
                .catch((e) => {
                    console.error(e);
                    progressing.current = false;
                    return resync();
                });
        }
        else globals.api.shift( currentZone.status.rid, !currentZone.status.shifted ).then( (r) => updateZone(r) )
            .catch((e) => {
                console.error(e);
                progressing.current = false;
                return resync();
            });
    }

    useSignal( 'eruin-map-shift', shift, [currentZone] );

    return <>
        <div ref={stages}>
            <Stage className={`canvas c2d ${webGlEnabled ? 'inactive' : ''}`} height={props.setup.h} width={props.setup.w}>
                <ScaleHelper.Provider value={ {scaler: scaler.current, ref: scaler} }>
                    { ready && <>
                        <AssetHelper.Provider value={{ theme: themeAssets, images: themeImages }}>
                            <Layer>
                                <MapBackdropLayer
                                    shifted={currentZone.status.shifted}
                                    current={currentZone.tileset}
                                    next={nextZone?.s ?? null}
                                    onStartShift={ shift }
                                    onShiftCompleted={() => {
                                        setCurrentZone( prev => { return nextZone.r } );
                                        setNextZone(null);
                                    }}
                                />
                                { (!nextZone || ( nextZone.r.status.shifted === currentZone.status.shifted && !nextZone.s.dz )) && <>
                                    { !currentZone.status.shifted && <MapActorZombiesLayer next={false} rid={currentZone.status.rid} zombies={currentZone.status.zombies} corridors={currentZone.status.corridors} { ...nextZone?.s ?? {} } /> }
                                    { nextZone && <MapActorZombiesLayer next={true} rid={nextZone.r.status.rid} zombies={nextZone.r.status.zombies} corridors={nextZone.r.status.corridors} { ...nextZone.s } /> }
                                </> }
                                <MapActorPlayerLayer { ...(nextZone?.s ?? {}) } noox={ (nextZone?.r ?? currentZone).status.timeout < 60 } />
                                <MapFOWLayer shadowColor="black" shadowOpacity={0.5} shadowDistance={0.5} shadowBlur={0.5}/>
                            </Layer>

                            <LayerUI
                                timeout={ (nextZone?.r ?? currentZone).status.timeout }
                                grace={ (nextZone?.r ?? currentZone).status.grace }
                                activity={ (nextZone?.r ?? currentZone).status.activity }
                                direction={ (nextZone?.r ?? currentZone).status.exit }
                                controls={{
                                    ...((nextZone?.r ?? currentZone)?.status?.move ?? {}),
                                    s: ((nextZone?.r ?? currentZone)?.status?.move ?? {})?.s || (nextZone?.r ?? currentZone).status.shifted
                                }}
                                onMove={ (dx, dy) => {
                                    if (moveLock.current || nextZone) return;
                                    moveLock.current = true;

                                    if (currentZone.status.shifted) globals.api.shift(currentZone.status.rid, false)
                                        .then(r => updateZone(r))
                                        .catch(resync)
                                        .finally( () => moveLock.current = false );
                                    else globals.api.move(currentZone.status.rid, dx, dy)
                                        .then(r => updateZone(r, dx, dy))
                                        .catch(resync)
                                        .finally( () => moveLock.current = false );
                                } }
                            />

                            <LayerGlitches enabled={webGlEnabled}/>
                        </AssetHelper.Provider>
                    </> }

                    { !ready && <>
                        <LayerLoading percent={ missingImages > 0 ? (1 - missingImages/totalImages) : 0}/>
                    </> }
                </ScaleHelper.Provider>
            </Stage>
            <canvas className={`canvas webgl  ${!webGlEnabled ? 'inactive' : ''}`} height={props.setup.h * window.devicePixelRatio} width={props.setup.w * window.devicePixelRatio}/>
        </div>
    </>
}

const LayerLoading = (props: {percent: number}) => {
    const {scaler} = useContext(ScaleHelper);

    return <Layer>
        <Rect stroke="#00ff00" fill="transparent" strokeWidth={ scaler.s(0.005) } { ...scaler.centerAt( 0.5, 0.5, 0.8, 0.075 ) } />
        <Rect fill="#00ff00" { ...scaler.centerAt( 0.5, 0.5, 0.78 * props.percent, 0.055 ) } />
    </Layer>
}
