/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

if (!jeeFrontEnd.plan3d) {
  jeeFrontEnd.plan3d = {
    SCREEN_WIDTH: null,
    SCREEN_HEIGHT: null,
    raycaster: null,
    mouse: null,
    EDIT_MODE : 0,
    CMDS : {},
    JEEDOM_OBJECT : [],
    container: null, 
    scene: null,
    camera: null,
    renderer: null,
    controls: null,
    init: function() {
      window.jeeP = this
      document.getElementById('div_pageContainer').style.height = '100%'
      if (getUrlVars('fullscreen') == '1') {
        document.getElementById('div_colPlan3d').removeClass('col-lg-10')
        document.getElementById('div_colPlan3d').addClass('col-lg-12')
        document.getElementById('div_colMenu').unseen()
        document.querySelectorAll('header').unseen()
        document.getElementById('div_mainContainer').style.marginTop = '-50px'
        if(wrap = document.getElementById('wrap')) wrap.style.marginBottom = '0px'
      }
      this.SCREEN_WIDTH = document.getElementById('div_display3d').offsetWidth
      this.SCREEN_HEIGHT = document.getElementById('div_display3d').offsetHeight - 5
      this.raycaster = new THREE.Raycaster()
      this.mouse = new THREE.Vector2()
      this.EDIT_MODE = 0
      jeeFrontEnd.plan3d.display3d(plan3dHeader_id)
    },
    setMouseFromEvent: function(event) {
      // Use the canvas' real position on screen: offsetLeft/offsetTop are relative to the
      // offsetParent and ignore the page header, so clicks were shifted vertically.
      const rect = event.target.getBoundingClientRect()
      jeeFrontEnd.plan3d.mouse.x = ((event.clientX - rect.left) / rect.width) * 2 - 1
      jeeFrontEnd.plan3d.mouse.y = -((event.clientY - rect.top) / rect.height) * 2 + 1
    },
    pickObject: function() {
      // First named object under the pointer. Unnamed objects such as the text widget sprites
      // (a large transparent rectangle around the label) are skipped, so they don't hide the
      // objects behind them.
      jeeFrontEnd.plan3d.raycaster.setFromCamera(jeeFrontEnd.plan3d.mouse, jeeFrontEnd.plan3d.camera)
      const intersects = jeeFrontEnd.plan3d.raycaster.intersectObjects(jeeFrontEnd.plan3d.scene.children, true)
      const hit = intersects.find(intersect => intersect.object.name != '')
      return hit ? hit.object : null
    },
    handleClick3d: function(event) {
      if (event.target.tagName != 'CANVAS') {
        return
      }
      document.getElementById('md_plan3dWidget').empty()
       if (jeeFrontEnd.plan3d.EDIT_MODE == 0) {
        jeeFrontEnd.plan3d.setMouseFromEvent(event)
        const object = jeeFrontEnd.plan3d.pickObject()
        if (object) {
          jeedom.plan3d.byName({
            global: false,
            name: object.name,
            plan3dHeader_id: plan3dHeader_id,
            error: function(request, status, error) {
              jeedomUtils.showAlert({
                message: error.message,
                level: 'danger'
              })
            },
            success: function(data) {
              if (data.html) {
                document.getElementById('md_plan3dWidget').html(data.html, true)
                jeedomUtils.positionEqLogic()
              }
            }
          })
        }
      }
    },
    render: function() {
      jeeFrontEnd.plan3d.renderer.render(jeeFrontEnd.plan3d.scene, jeeFrontEnd.plan3d.camera)
    },
    animate: function() {
      requestAnimationFrame(jeeFrontEnd.plan3d.animate)
      jeeFrontEnd.plan3d.render()
      jeeFrontEnd.plan3d.controls.update()
    },
    refresh3dObject: function() {
      jeeFrontEnd.plan3d.CMDS = {}
      for (const i in jeeFrontEnd.plan3d.JEEDOM_OBJECT) {
        const object = jeeFrontEnd.plan3d.scene.getObjectByProperty('uuid', jeeFrontEnd.plan3d.JEEDOM_OBJECT[i])
        if (object) {
          jeeFrontEnd.plan3d.scene.remove(object)
        }
      }
      jeeFrontEnd.plan3d.JEEDOM_OBJECT = []
      jeeFrontEnd.plan3d.add3dObjects(plan3dHeader_id)
    },
    add3dObject: function(_info) {
      if (!_info.configuration || !_info.configuration['3d::widget'] || _info.configuration['3d::widget'] == '') {
        return
      }
      const object = jeeFrontEnd.plan3d.scene.getObjectByName(_info.name)
      if (!object) {
        return
      }
      if (jeedom3d[_info.configuration['3d::widget']]) {
        if (jeedom3d[_info.configuration['3d::widget']].reset) {
          jeedom3d[_info.configuration['3d::widget']].reset(_info, object)
        }
        jeedom3d[_info.configuration['3d::widget']].create(_info, object)
      }
    },
    add3dObjects: function(_id) {
      jeedom.plan3d.byplan3dHeader({
        plan3dHeader_id: _id,
        error: function(error) {
          jeedomUtils.showAlert({
            message: error.message,
            level: 'danger'
          })
        },
        success: function(data) {
          for (const i in data) {
            jeeFrontEnd.plan3d.add3dObject(data[i])
          }
          
        }
      })
    },
    display3d: function(_id) {
      if (_id == -1) {
        return
      }
      jeedom.plan3d.getHeader({
        id: _id,
        error: function(error) {
          jeedomUtils.showAlert({
            message: error.message,
            level: 'danger'
          })
        },
        success: function(data) {
          if (!data.configuration || !data.configuration.path || !data.configuration.objfile) {
            return
          }
          domUtils.showLoading()
          projector = new THREE.Projector()
          jeeFrontEnd.plan3d.mouseVector = new THREE.Vector3()
          THREE.Vector3.Zero = new THREE.Vector3(0, 0, 0)
          THREE.Vector3.XAxis = new THREE.Vector3(1, 0, 0)
          jeeFrontEnd.plan3d.container = document.getElementById("div_display3d")
          jeeFrontEnd.plan3d.scene = new THREE.Scene()
          if (data.configuration.backgroundColor && data.configuration.backgroundColor != '#000000') {
            jeeFrontEnd.plan3d.scene.background = new THREE.Color(data.configuration.backgroundColor)
          } else {
            jeeFrontEnd.plan3d.scene.background = new THREE.Color(0xaaaaaa)
          }
          jeeFrontEnd.plan3d.camera = new THREE.PerspectiveCamera(45, jeeFrontEnd.plan3d.SCREEN_WIDTH / jeeFrontEnd.plan3d.SCREEN_HEIGHT, 0.1, 99999999)
          jeeFrontEnd.plan3d.scene.add(jeeFrontEnd.plan3d.camera)
          let hemiLight
          if (data.configuration.globalLightPower) {
            hemiLight = new THREE.HemisphereLight(0xffffff, 0xffffff, data.configuration.globalLightPower)
          } else {
            hemiLight = new THREE.HemisphereLight(0xffffff, 0xffffff, 0.3)
          }
          jeeFrontEnd.plan3d.scene.add(hemiLight)
          jeeFrontEnd.plan3d.renderer  = new THREE.WebGLRenderer({
            antialias: true
          })
          // Render at the screen's real pixel density, otherwise the scene is blurry on HiDPI/mobile screens
          jeeFrontEnd.plan3d.renderer.setPixelRatio(window.devicePixelRatio || 1)
          jeeFrontEnd.plan3d.renderer.setSize(jeeFrontEnd.plan3d.SCREEN_WIDTH, jeeFrontEnd.plan3d.SCREEN_HEIGHT)
          jeeFrontEnd.plan3d.container.appendChild(jeeFrontEnd.plan3d.renderer.domElement)
          if (data.configuration.mtlfile && data.configuration.mtlfile != '') {
            domUtils.showLoading()
            const mtlLoader = new THREE.MTLLoader()
            mtlLoader.setPath(data.configuration.path)
            mtlLoader.load(data.configuration.mtlfile, function(materials) {
              domUtils.showLoading()
              materials.lights = false
              materials.preload()
              const objLoader = new THREE.OBJLoader()
              objLoader.setMaterials(materials)
              objLoader.load(data.configuration.path + data.configuration.objfile, function(object) {
                document.getElementById('span_loadPercent3dPlan')?.remove()
                const bBox = new THREE.Box3().setFromObject(object)
                jeeFrontEnd.plan3d.camera.position.set(bBox.max.x * 1.3, bBox.max.y * 1.3, bBox.max.z * 1.3)
                object.position.x = -(bBox.max.x - bBox.min.x) / 2
                object.position.y = -bBox.min.y
                object.position.z = -(bBox.max.z - bBox.min.z) / 2
                jeeFrontEnd.plan3d.scene.add(object)
                jeeFrontEnd.plan3d.camera.lookAt(object.position)
                jeeFrontEnd.plan3d.add3dObjects(_id)
                domUtils.hideLoading()
              }, function(progress) {
                document.getElementById('span_loadPercent3dPlan')?.remove()
                document.body.insertAdjacentHTML('beforeend','<span id="span_loadPercent3dPlan" style="font-size:4em;z-index:9999;position:fixed;top: 40%;left : 47%;">2/2 : ' + Math.round((progress.loaded / progress.total) * 100) + '%' + '</span>')
                if(progress.loaded == progress.total){
                 setTimeout( jeeFrontEnd.plan3d.render, 1000);
                }
              }, function(error) {
                console.log(error)
              })
            }, function(progress) {
              document.getElementById('span_loadPercent3dPlan')?.remove()
              document.body.insertAdjacentHTML('beforeend','<span id="span_loadPercent3dPlan" style="font-size:4em;z-index:9999;position:fixed;top: 40%;left : 47%;">1/2 : ' + Math.round((progress.loaded / progress.total) * 100) + '%' + '</span>')
            }, function(error) {
              console.log(error)
            })
          } else {
            domUtils.showLoading()
            const objLoader = new THREE.OBJLoader()
            objLoader.load(data.configuration.path + data.configuration.objfile, function(object) {
              document.getElementById('span_loadPercent3dPlan')?.remove()
              const bBox = new THREE.Box3().setFromObject(object)
              jeeFrontEnd.plan3d.camera.position.set(bBox.max.x * 1.3, bBox.max.y * 1.3, bBox.max.z * 1.3)
              object.position.x = -(bBox.max.x - bBox.min.x) / 2
              object.position.y = -bBox.min.y
              object.position.z = -(bBox.max.z - bBox.min.z) / 2
              jeeFrontEnd.plan3d.scene.add(object)
              jeeFrontEnd.plan3d.camera.lookAt(object.position)
              jeeFrontEnd.plan3d.add3dObjects(_id)
              domUtils.hideLoading()
            }, function(progress) {
              document.getElementById('span_loadPercent3dPlan')?.remove()
              document.body.insertAdjacentHTML('beforeend','<span id="span_loadPercent3dPlan" style="font-size:4em;z-index:9999;position:fixed;top: 40%;left : 51%;">' + Math.round((progress.loaded / progress.total) * 100) + '%' + '</span>')
            }, function(error) {
              console.log(error)
            })
          }
          jeeFrontEnd.plan3d.controls = new THREE.OrbitControls(jeeFrontEnd.plan3d.camera, jeeFrontEnd.plan3d.renderer.domElement)
          jeeFrontEnd.plan3d.controls.maxPolarAngle = 0.9 * Math.PI / 2
          jeeFrontEnd.plan3d.controls.addEventListener('change', jeeFrontEnd.plan3d.render)
          jeeFrontEnd.plan3d.scene.add(new THREE.HemisphereLight(0xffffbb, 0x080820, 0.5))
          jeeFrontEnd.plan3d.renderer.render(jeeFrontEnd.plan3d.scene, jeeFrontEnd.plan3d.camera)
          jeeFrontEnd.plan3d.animate()
        }
      })
    }
  }
}

window.registerEvent('click', function(event) {
  if (!event.path) {
    return
  }
})

document.getElementById('bt_editMode').addEventListener('click', function(event) {
  const _target = event.target.closest('#bt_editMode')
  jeeFrontEnd.plan3d.EDIT_MODE = (jeeFrontEnd.plan3d.EDIT_MODE == 0) ? 1 : 0
  if (jeeFrontEnd.plan3d.EDIT_MODE) {
    _target.classList.remove('btn-default')
    _target.classList.add('btn-success')
    document.getElementById('div_btEdit').seen()
  } else {
    _target.classList.remove('btn-success')
    _target.classList.add('btn-default')
    document.getElementById('div_btEdit').unseen()
    jeeFrontEnd.plan3d.refresh3dObject()
  }
  return
});

document.getElementById('bt_showAllObject').addEventListener('click', function(event) {
    jeedom.plan3d.byplan3dHeader({
      plan3dHeader_id: plan3dHeader_id,
      error: function(error) {
        jeedomUtils.showAlert({
          message: error.message,
          level: 'danger'
        })
      },
      success: function(data) {
        for (const i in data) {
          const object = jeeFrontEnd.plan3d.scene.getObjectByName(data[i].name)
          if (object) {
            object.visible = true
          }
        }
      }
    })
});

document.getElementById('bt_plan3dHeaderConfigure').addEventListener('click', function(event) {
  jeeDialog.dialog({
    id: 'jee_modal',
    title: "{{Configuration du plan 3D}}",
    contentUrl: 'index.php?v=d&modal=plan3dHeader.configure&plan3dHeader_id=' + plan3dHeader_id
  })
});

document.getElementById('bt_plan3dHeaderAdd').addEventListener('click', function(event) {
  jeeDialog.prompt("{{Nom du design 3D ?}}", function(result) {
    if (result !== null) {
      jeedom.plan3d.saveHeader({
        plan3dHeader: {
          name: result
        },
        error: function(error) {
          jeedomUtils.showAlert({
            message: error.message,
            level: 'danger'
          })
        },
        success: function(data) {
          window.location = 'index.php?v=d&p=plan3d&plan3d_id=' + data.id
        }
      })
    }
  })
});

document.getElementById('bt_plan3dHeaderFullScreen').addEventListener('click', function(event) {
  window.location.href = 'index.php?v=d&fullscreen=1&p=plan3d&plan3d_id=' + plan3dHeader_id
});

document.body.registerEvent('cmd::update', function(_event) {
  if (jeeFrontEnd.plan3d.EDIT_MODE) {
    return
  }
  for (const i in _event.detail) {
    if (jeeFrontEnd.plan3d.CMDS[_event.detail[i].cmd_id]) {
      for (const j in jeeFrontEnd.plan3d.CMDS[_event.detail[i].cmd_id]) {
        try {
          jeedom3d[j].update(_event.detail[i])
        } catch (e) {

        }
      }
    }
  }
})

window.registerEvent('resize', function() {
  jeeFrontEnd.plan3d.SCREEN_WIDTH = document.getElementById('div_display3d').offsetWidth
  jeeFrontEnd.plan3d.SCREEN_HEIGHT = document.getElementById('div_display3d').offsetHeight - 5
  try {
    jeeFrontEnd.plan3d.camera.aspect = jeeFrontEnd.plan3d.SCREEN_WIDTH / jeeFrontEnd.plan3d.SCREEN_HEIGHT
    jeeFrontEnd.plan3d.camera.updateProjectionMatrix()
    jeeFrontEnd.plan3d.renderer.setSize(jeeFrontEnd.plan3d.SCREEN_WIDTH, jeeFrontEnd.plan3d.SCREEN_HEIGHT)
  } catch (error) { }
}, false)

window.registerEvent('dblclick', function(event) {
  if (!jeeFrontEnd.plan3d.EDIT_MODE || event.target.tagName != 'CANVAS') {
    return
  }
  jeeFrontEnd.plan3d.setMouseFromEvent(event)
  const object = jeeFrontEnd.plan3d.pickObject()
  if (object) {
    jeeDialog.dialog({
      id: 'jee_modal',
      title: "{{Configuration de l\'objet}}",
      contentUrl: 'index.php?v=d&modal=plan3d.configure&plan3dHeader_id=' + plan3dHeader_id + '&name=' + object.name
    })
  }
}, false)

// No 'touchend' listener: browsers fire a click after a tap (with coordinates), and
// touchend also fires at the end of an orbit drag, which would open a widget.
window.registerEvent('click', jeeFrontEnd.plan3d.handleClick3d, false)

/***************************************JEEDOM 3D OBJECT***************************/

jeedom3d = function() { }

/***************************************LIGHT***************************/

jeedom3d.light = function() { }

jeedom3d.light.create = function(_info, _object) {
  const bBox = new THREE.Box3().setFromObject(_object)
  light = new THREE.PointLight(new THREE.Color('#ffffff'), 0, 300, 2)
  light.position.set((bBox.max.x - bBox.min.x) / 2 + bBox.min.x, (bBox.max.y - bBox.min.y) / 2 + bBox.min.y, (bBox.max.z - bBox.min.z) / 2 + bBox.min.z)
  light.castShadow = true
  jeeFrontEnd.plan3d.JEEDOM_OBJECT.push(light.uuid)
  jeeFrontEnd.plan3d.scene.add(light)
  if (!_info.additionalData.cmd_id) {
    return
  }
  if (!jeeFrontEnd.plan3d.CMDS[_info.additionalData.cmd_id]) {
    jeeFrontEnd.plan3d.CMDS[_info.additionalData.cmd_id] = {
      'light': []
    }
  } else if (!jeeFrontEnd.plan3d.CMDS[_info.additionalData.cmd_id]['light']) {
    jeeFrontEnd.plan3d.CMDS[_info.additionalData.cmd_id]['light'] = []
  }
  jeeFrontEnd.plan3d.CMDS[_info.additionalData.cmd_id]['light'].push({
    object: light,
    info: _info
  })
  jeedom3d.light.update({
    display_value: _info.additionalData.state,
    cmd_id: _info.additionalData.cmd_id
  })
}

jeedom3d.light.update = function(_options) {
  const lights = jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['light']
  for (const i in lights) {
    const max = lights[i].info.configuration['3d::widget::light::power'] || 6
    let intensity = 0
    let color = '#ffffff'
    if (_options.display_value) {
      intensity = max
      if (lights[i].info.additionalData.subType == 'numeric') {
        intensity = (max / 100) * _options.display_value
      }
      else if (lights[i].info.additionalData.subType == 'string') {
        color = _options.display_value
        if (color == '#000000') {
          intensity = 0
        }
      }
      else if (lights[i].info.additionalData.subType == 'binary' && _options.display_value == 0) {
        intensity = 0
      }
    }
    lights[i].object.intensity = intensity
    lights[i].object.color = new THREE.Color(color)
  }
}

/***************************************TEXT***************************/

jeedom3d.text = function() { }
jeedom3d.text.data = {}

jeedom3d.text.reset = function(_info, _object) {
  if (!jeedom3d.text.data[_object.uuid]) {
    return
  }
  for (const j in jeeFrontEnd.plan3d.scene.children) {
    if (jeeFrontEnd.plan3d.scene.children[j].uuid == jeedom3d.text.data[_object.uuid]) {
      jeeFrontEnd.plan3d.scene.remove(jeeFrontEnd.plan3d.scene.children[j])
    }
  }
}

jeedom3d.text.create = function(_info, _object) {
  const text = jeedom3d.text.generate(_info, _object, _info.additionalData.text)
  jeeFrontEnd.plan3d.scene.add(text)
  jeedom3d.text.data[_object.uuid] = text.uuid
  if (_info.additionalData.cmds) {
    for (const i in _info.additionalData.cmds) {
      cmd_id = _info.additionalData.cmds[i]
      if (!jeeFrontEnd.plan3d.CMDS[cmd_id]) {
        jeeFrontEnd.plan3d.CMDS[cmd_id] = {
          'text': []
        }
      } else if (!jeeFrontEnd.plan3d.CMDS[cmd_id]['text']) {
        jeeFrontEnd.plan3d.CMDS[cmd_id]['text'] = []
      }
      jeeFrontEnd.plan3d.CMDS[cmd_id]['text'].push({
        text: text,
        info: _info,
        object: _object
      })
    }
  }
}

jeedom3d.text.update = function(_options) {
  const texts = jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['text']
  for (const i in texts) {
    if (_options.object && _options.object != texts[i].object) {
      continue
    }
    if (_options.text) {
      const text = jeedom3d.text.generate(texts[i].info, texts[i].object, data.additionalData.text)
      for (const j in jeeFrontEnd.plan3d.scene.children) {
        if (jeeFrontEnd.plan3d.scene.children[j].uuid == texts[i].text.uuid) {
          jeeFrontEnd.plan3d.scene.remove(jeeFrontEnd.plan3d.scene.children[j])
        }
      }
      jeeFrontEnd.plan3d.scene.add(text)
      jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['text'][i].text = text
    } else {
      jeedom.plan3d.byId({
        id: texts[i].info.id,
        global: false,
        async: false,
        success: function(data) {
          const text = jeedom3d.text.generate(texts[i].info, texts[i].object, data.additionalData.text)
          for (const j in jeeFrontEnd.plan3d.scene.children) {
            if (jeeFrontEnd.plan3d.scene.children[j].uuid == texts[i].text.uuid) {
              jeeFrontEnd.plan3d.scene.remove(jeeFrontEnd.plan3d.scene.children[j])
            }
          }
          jeeFrontEnd.plan3d.JEEDOM_OBJECT.push(text.uuid)
          jeeFrontEnd.plan3d.scene.add(text)
          jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['text'][i].text = text
        }
      })
    }
  }
}

jeedom3d.text.generate = function(_options, _object, _text) {
  const borderColor = jeedomUtils.hexToRgb(_options.configuration['3d::widget::text::bordercolor'])
  borderColor.a = parseFloat(_options.configuration['3d::widget::text::bordertransparency'])
  const backgroundColor = jeedomUtils.hexToRgb(_options.configuration['3d::widget::text::backgroundcolor'])
  backgroundColor.a = parseFloat(_options.configuration['3d::widget::text::backgroundtransparency'])
  const textColor = jeedomUtils.hexToRgb(_options.configuration['3d::widget::text::textcolor'])
  textColor.a = parseFloat(_options.configuration['3d::widget::text::texttransparency'])
  const spritey = jeedom3d.text.makeTextSprite(_text, {
    fontsize: parseInt(_options.configuration['3d::widget::text::fontsize']),
    borderColor: borderColor,
    backgroundColor: backgroundColor,
    textColor: textColor
  })
  const bBox = new THREE.Box3().setFromObject(_object)
  spritey.position.set((bBox.max.x - bBox.min.x) / 2 + bBox.min.x, bBox.max.y + parseInt(_options.configuration['3d::widget::text::space::z']), (bBox.max.z - bBox.min.z) / 2 + bBox.min.z)
  return spritey
}


jeedom3d.text.makeTextSprite = function(message, parameters) {
  message = " " + message + " "
  if (parameters === undefined) parameters = {}
  const fontface = parameters.hasOwnProperty("fontface") ? parameters["fontface"] : "Arial"
  const fontsize = parameters.hasOwnProperty("fontsize") ? parameters["fontsize"] : 18
  const borderThickness = parameters.hasOwnProperty("borderThickness") ? parameters["borderThickness"] : 2
  const borderColor = parameters.hasOwnProperty("borderColor") ? parameters["borderColor"] : {
    r: 0,
    g: 0,
    b: 0,
    a: 1.0
  }
  const backgroundColor = parameters.hasOwnProperty("backgroundColor") ? parameters["backgroundColor"] : {
    r: 255,
    g: 255,
    b: 255,
    a: 1.0
  }
  const textColor = parameters.hasOwnProperty("textColor") ? parameters["textColor"] : {
    r: 0,
    g: 0,
    b: 0,
    a: 1.0
  }
  const canvas = document.createElement('canvas')

  const context = canvas.getContext('2d')
  context.font = "Bold " + fontsize + "px " + fontface
  const texts = message.split('\n')
  const totalLine = texts.length
  const textWidth = jeedom3d.text.getMaxWidth(context, texts)
  const size = Math.max(300, textWidth + 2 * borderThickness)
  // Draw at a higher resolution in a power-of-two canvas: WebGL would otherwise downscale
  // the texture to 256 px, which makes the text blurry
  const resolution = 1024
  canvas.width = resolution
  canvas.height = resolution
  context.scale(resolution / size, resolution / size)
  context.font = "Bold " + fontsize + "px " + fontface
  context.fillStyle = "rgba(" + backgroundColor.r + "," + backgroundColor.g + "," + backgroundColor.b + "," + backgroundColor.a + ")"
  context.strokeStyle = "rgba(" + borderColor.r + "," + borderColor.g + "," + borderColor.b + "," + borderColor.a + ")"
  context.lineWidth = borderThickness
  const totalTextHeight = fontsize * 1.2 * totalLine
  jeedom3d.text.roundRect(context, (size / 2 - textWidth / 2) - borderThickness / 2, size / 2 - fontsize / 2 - totalTextHeight / 2, textWidth + borderThickness, totalTextHeight + fontsize / 2, 6)
  context.fillStyle = "rgba(" + textColor.r + "," + textColor.g + "," + textColor.b + "," + textColor.a + ")"
  const startY = size / 2 - totalTextHeight / 2 + fontsize / 2
  for (let i = 0; i < totalLine; i++) {
    const curWidth = context.measureText(texts[i]).width
    context.fillText(texts[i], size / 2 - curWidth / 2, startY + fontsize * i * 1.2)
  }
  const texture = new THREE.Texture(canvas)
  texture.needsUpdate = true
  const spriteMaterial = new THREE.SpriteMaterial({
    map: texture
  })
  const sprite = new THREE.Sprite(spriteMaterial)
  sprite.scale.set(300, 150, 1.0)
  return sprite
}

jeedom3d.text.roundRect = function(ctx, x, y, w, h, r) {
  ctx.beginPath()
  ctx.moveTo(x + r, y)
  ctx.lineTo(x + w - r, y)
  ctx.quadraticCurveTo(x + w, y, x + w, y + r)
  ctx.lineTo(x + w, y + h - r)
  ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h)
  ctx.lineTo(x + r, y + h)
  ctx.quadraticCurveTo(x, y + h, x, y + h - r)
  ctx.lineTo(x, y + r)
  ctx.quadraticCurveTo(x, y, x + r, y)
  ctx.closePath()
  ctx.fill()
  ctx.stroke()
}

jeedom3d.text.getMaxWidth = function(context, texts) {
  let maxWidth = 0
  for (const i in texts)
    maxWidth = Math.max(maxWidth, context.measureText(texts[i]).width)
  return maxWidth
}

/***************************************DOOR***************************/

jeedom3d.door = function() { }
jeedom3d.door.data = {}

jeedom3d.door.reset = function(_info, _object) {
  if (jeedom3d.door.data[_object.uuid]) {
    _object.material.color = jeedom3d.door.data[_object.uuid]
  }
}

jeedom3d.door.create = function(_info, _object) {
  _object.material = _object.material.clone()
  for (const i in _info.additionalData.cmds) {
    if (_info.additionalData.cmds[i] == '') {
      continue
    }
    cmd_id = _info.additionalData.cmds[i]
    if (!jeeFrontEnd.plan3d.CMDS[cmd_id]) {
      jeeFrontEnd.plan3d.CMDS[cmd_id] = {
        'door': []
      }
    } else if (!jeeFrontEnd.plan3d.CMDS[cmd_id]['door']) {
      jeeFrontEnd.plan3d.CMDS[cmd_id]['door'] = []
    }
    jeeFrontEnd.plan3d.CMDS[cmd_id]['door'].push({
      object: _object,
      info: _info
    })
    jeedom3d.door.update({
      value: _info.additionalData.state,
      cmd_id: cmd_id,
      object: _object
    })
  }
}

jeedom3d.door.update = function(_options) {
  const doors = jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['door']
  for (const i in doors) {
    if (_options.object && _options.object != doors[i].object) {
      continue
    }
    if (_options.value) {
      jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['door'][i].info.lastPosition = jeedom3d.door.doUpdate(_options.value, doors[i])
    } else {
      jeedom.plan3d.byId({
        id: doors[i].info.id,
        global: false,
        async: false,
        success: function(data) {
          jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['door'][i].info.lastPosition = jeedom3d.door.doUpdate(data.additionalData.state, doors[i])
        }
      })
    }
  }
}

jeedom3d.door.doUpdate = function(_state, _door) {
  let result = ''
  const convert = {
    0: _door.info.configuration['3d::widget::door::windowopen'],
    1: _door.info.configuration['3d::widget::door::windowclose'],
    2: _door.info.configuration['3d::widget::door::shutterclose']
  }
  const enable = {
    0: _door.info.configuration['3d::widget::door::windowopen::enableColor'],
    1: _door.info.configuration['3d::widget::door::windowclose::enableColor'],
    2: _door.info.configuration['3d::widget::door::shutterclose::enableColor']
  }
  if (convert[_state] && enable[_state] && enable[_state] == 1) {
    if (!jeedom3d.door.data[_door.object.uuid]) {
      jeedom3d.door.data[_door.object.uuid] = {
        r: _door.object.material.color.r,
        g: _door.object.material.color.g,
        b: _door.object.material.color.b
      }
    }
    _door.object.material.color.set(convert[_state])
  }
  if (!_door.info.lastPosition || _door.info.lastPosition == '') {
    _door.info.lastPosition = 'close'
  }
  if (parseInt(_door.info.configuration['3d::widget::door::rotate']) == 1) {
    rparams = {
      mode: [_door.info.configuration['3d::widget::door::rotate::0'], _door.info.configuration['3d::widget::door::rotate::1']]
    }
    if (_door.info.lastPosition == 'close') {
      rparams.repeat = parseInt(_door.info.configuration['3d::widget::door::rotate::way'])
    } else {
      rparams.repeat = (parseInt(_door.info.configuration['3d::widget::door::rotate::way']) == 1) ? 3 : 1
    }
    if (_state == 0 && _door.info.lastPosition == 'close') {
      jeedom3d.door.rotate(_door.object, rparams)
      result = 'open'
    }
    if (_state == 1 && _door.info.lastPosition == 'open') {
      jeedom3d.door.rotate(_door.object, rparams)
      result = 'close'
    }
  } else if (parseInt(_door.info.configuration['3d::widget::door::translate']) == 1) {
    if (_door.info.lastPosition == 'close') {
      tparams = {
        way: _door.info.configuration['3d::widget::door::translate::way']
      }
    } else {
      if (_door.info.configuration['3d::widget::door::translate::way'] == 'left') {
        tparams = {
          way: 'right'
        }
      } else if (_door.info.configuration['3d::widget::door::translate::way'] == 'right') {
        tparams = {
          way: 'left'
        }
      } else if (_door.info.configuration['3d::widget::door::translate::way'] == 'up') {
        tparams = {
          way: 'down'
        }
      } else if (_door.info.configuration['3d::widget::door::translate::way'] == 'down') {
        tparams = {
          way: 'up'
        }
      }
    }
    tparams.repeat = (_door.info.configuration['3d::widget::door::translate::repeat']) ? _door.info.configuration['3d::widget::door::translate::repeat'] : 1
    if (_state == 0 && _door.info.lastPosition == 'close') {
      jeedom3d.door.translate(_door.object, tparams)
      result = 'open'
    }
    if (_state == 1 && _door.info.lastPosition == 'open') {
      jeedom3d.door.translate(_door.object, tparams)
      result = 'close'
    }
  } else if (parseInt(_door.info.configuration['3d::widget::door::hide']) == 1) {
    if (!_door.info.lastPosition || _door.info.lastPosition == '') {
      _door.info.lastPosition = 'close'
    }
    if (_state == 0 && _door.info.lastPosition == 'close') {
      _door.object.visible = false
      result = 'open'
    }
    if (_state == 1 && _door.info.lastPosition == 'open') {
      jeedom3d.door.translate(_door.object, tparams)
      _door.object.visible = true
      result = 'close'
    }
  } else if (parseInt(_door.info.configuration['3d::widget::shutter::hide']) == 1) {
    if (_state == 2) {
      _door.object.visible = true
    } else {
      _door.object.visible = false
    }
  }
  return result
}

jeedom3d.door.rotate = function(_obj, _params) {
  if (!_params.repeat || !_params.mode) {
    return
  }
  for (let i = 0; i < _params.repeat; i++) {
    const bBox = new THREE.Box3().setFromObject(_obj)
    const size = {
      x: bBox.max.x - bBox.min.x,
      y: bBox.max.y - bBox.min.y,
      z: bBox.max.z - bBox.min.z
    }
    const center = _obj.geometry.center()
    const translate = {}
    translate.y = -center.y
    _obj.rotation.y += Math.PI / 2
    if (_params.mode[0] == 'left') {
      translate.z = -center.x - size.x / 2
    } else {
      translate.z = -center.x + size.x / 2
    }
    if (_params.mode[1] == 'front') {
      translate.x = center.z - size.x / 2
    } else {
      translate.x = center.z + size.x / 2
    }
    _obj.geometry.applyMatrix(new THREE.Matrix4().makeTranslation(translate.x, translate.y, translate.z))
  }
}

jeedom3d.door.translate = function(_obj, _params) {
  if (!_params.repeat || !_params.way) {
    return
  }
  for (let i = 0; i < _params.repeat; i++) {
    const bBox = new THREE.Box3().setFromObject(_obj)
    const size = {
      x: bBox.max.x - bBox.min.x,
      y: bBox.max.y - bBox.min.y,
      z: bBox.max.z - bBox.min.z
    }
    const translate = {}
    if (_params.way == 'right') {
      translate.x = size.x
      translate.y = 0
    } else if (_params.way == 'left') {
      translate.x = -size.x
      translate.y = 0
    } else if (_params.way == 'up') {
      translate.y = size.y
      translate.x = 0
    } else if (_params.way == 'down') {
      translate.y = -size.y
      translate.x = 0
    }
    translate.z = 0
    _obj.geometry.applyMatrix(new THREE.Matrix4().makeTranslation(translate.x, translate.y, translate.z))
  }
}


/***************************************CONDITIONAL COLOR***************************/

jeedom3d.conditionalColor = function() { }
jeedom3d.conditionalColor.data = {}

jeedom3d.conditionalColor.reset = function(_info, _object) {
  if (jeedom3d.conditionalColor.data[_object.uuid]) {
    _object.material.color = jeedom3d.conditionalColor.data[_object.uuid]
  }
}

jeedom3d.conditionalColor.create = function(_info, _object) {
  _object.material = _object.material.clone()
  for (const i in _info.additionalData.cmds) {
    cmd_id = _info.additionalData.cmds[i]
    if (!jeeFrontEnd.plan3d.CMDS[cmd_id]) {
      jeeFrontEnd.plan3d.CMDS[cmd_id] = {
        'conditionalColor': []
      }
    } else if (!jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalColor']) {
      jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalColor'] = []
    }
    jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalColor'].push({
      object: _object,
      info: _info
    })
    jeedom3d.conditionalColor.update({
      color: _info.additionalData.color,
      cmd_id: cmd_id,
      object: _object
    })
  }
}

jeedom3d.conditionalColor.update = function(_options) {
  const conditionalColor = jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['conditionalColor']
  for (const i in conditionalColor) {
    if (_options.object && _options.object != conditionalColor[i].object) {
      continue
    }
    if (_options.color) {
      if (!jeedom3d.conditionalColor.data[conditionalColor[i].object.uuid]) {
        jeedom3d.conditionalColor.data[conditionalColor[i].object.uuid] = {
          r: conditionalColor[i].object.material.color.r,
          g: conditionalColor[i].object.material.color.g,
          b: conditionalColor[i].object.material.color.b
        }
      }
      conditionalColor[i].object.material.color.set(_options.color)
    } else {
      jeedom.plan3d.byId({
        id: conditionalColor[i].info.id,
        global: false,
        async: false,
        success: function(data) {
          if (data.additionalData.color == '') {
            return
          }
          if (!jeedom3d.conditionalColor.data[conditionalColor[i].object.uuid]) {
            jeedom3d.conditionalColor.data[conditionalColor[i].object.uuid] = {
              r: conditionalColor[i].object.material.color.r,
              g: conditionalColor[i].object.material.color.g,
              b: conditionalColor[i].object.material.color.b
            }
          }
          conditionalColor[i].object.material.color.set(new THREE.Color(data.additionalData.color))
        }
      })
    }
  }
}

/***************************************CONDITIONAL SHOW***************************/

jeedom3d.conditionalShow = function() { }

jeedom3d.conditionalShow.reset = function(_info, _object) {
  _object.visible = true
}

jeedom3d.conditionalShow.create = function(_info, _object) {
  for (const i in _info.additionalData.cmds) {
    cmd_id = _info.additionalData.cmds[i]
    if (!jeeFrontEnd.plan3d.CMDS[cmd_id]) {
      jeeFrontEnd.plan3d.CMDS[cmd_id] = {
        'conditionalShow': []
      }
    } else if (!jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalShow']) {
      jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalShow'] = []
    }
    jeeFrontEnd.plan3d.CMDS[cmd_id]['conditionalShow'].push({
      object: _object,
      info: _info
    })
    jeedom3d.conditionalShow.update({
      show: _info.additionalData.show,
      cmd_id: cmd_id,
      object: _object
    })
  }
}

jeedom3d.conditionalShow.update = function(_options) {
  const conditionalShow = jeeFrontEnd.plan3d.CMDS[_options.cmd_id]['conditionalShow']
  for (const i in conditionalShow) {
    if (_options.object && _options.object != conditionalShow[i].object) {
      continue
    }
    if (typeof _options.show != 'undefined') {
      _options.object.visible = _options.show
    } else {
      jeedom.plan3d.byId({
        id: conditionalShow[i].info.id,
        global: false,
        async: false,
        success: function(data) {
          if (typeof data.additionalData.show == 'undefined') {
            return
          }
          conditionalShow[i].object.visible = data.additionalData.show
        }
      })
    }
  }
}

jeeFrontEnd.plan3d.init()
